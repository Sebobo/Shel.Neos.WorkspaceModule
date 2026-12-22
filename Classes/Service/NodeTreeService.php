<?php

/*
 * This file is part of the Shel.Neos.WorkspaceModule package.
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

declare(strict_types=1);

namespace Shel\Neos\WorkspaceModule\Service;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Repository\NodeDataRepository;
use Neos\ContentRepository\Domain\Service\Context;
use Neos\ContentRepository\Domain\Utility\NodePaths;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\ContentContextFactory;
use Neos\Neos\Service\PublishingService;

/**
 * The place of a node in the content tree and in the workspace it is published to.
 *
 * The ancestors of a node are looked up by their path: the path of a node is known even when
 * the node itself is gone, and the node that is looked up is the one of the workspace the
 * change is in - with the published version as the fallback.
 */
#[Flow\Scope('singleton')]
final class NodeTreeService
{
    /**
     * The nodes of the base workspace, cached for the lifetime of the request.
     *
     * Whether a change is new and whether it was moved are asked for every time a change is
     * described, and every question is a question to the database.
     *
     * @var array<string, NodeInterface|null>
     */
    private array $baseNodeCache = [];

    /**
     * The nodes the changes of a document sit below, cached for the lifetime of the request.
     *
     * @var array<string, NodeInterface|null>
     */
    private array $ancestorCache = [];

    /**
     * The site node names that exist, cached for the lifetime of the request.
     *
     * The site of a document is asked for for every document of the review and for every
     * ancestor of it - and every question is a question to the database.
     *
     * @var array<string, bool>
     */
    private array $siteNodeNameCache = [];

    /**
     * The documents a document sits below, cached for the lifetime of the request.
     *
     * @var array<string, list<NodeInterface>>
     */
    private array $documentAncestorsCache = [];

    /**
     * The document a node belongs to, cached for the lifetime of the request.
     *
     * @var array<string, NodeInterface|null>
     */
    private array $closestDocumentCache = [];

    public function __construct(
        private readonly ContentContextFactory $contextFactory,
        private readonly NodeDataRepository $nodeDataRepository,
        private readonly PublishingService $publishingService,
        private readonly SiteRepository $siteRepository,
    ) {
    }

    /**
     * The document a node belongs to, which is the closest document above it.
     *
     * The parents of a node are looked up by their path: the path of a node is known even
     * when the node itself is gone, and the chain of the parents is the same for every node
     * that sits at the same path - so it is walked once for all of them.
     */
    public function closestDocument(NodeInterface $node): ?NodeInterface
    {
        $cacheKey = $node->getContext()->getWorkspaceName() . '|' . $node->getPath() . '|'
            . json_encode($node->getDimensions());
        if (array_key_exists($cacheKey, $this->closestDocumentCache)) {
            return $this->closestDocumentCache[$cacheKey];
        }

        $document = $this->walkUpToDocument($node);
        $this->closestDocumentCache[$cacheKey] = $document;

        return $document;
    }

    /**
     * The chain of the parents of a node, up to the document it belongs to.
     */
    private function walkUpToDocument(NodeInterface $node): ?NodeInterface
    {
        $current = $node;
        while (true) {
            if ($current->getNodeType()->isOfType('Neos.Neos:Document')) {
                return $current;
            }
            $parentPath = $current->getParentPath();
            if ($parentPath === '' || $parentPath === '/') {
                return null;
            }
            $parent = $this->nodeAtPath($parentPath, $node->getContext());
            if (!$parent instanceof NodeInterface) {
                // The parent does not exist (any more) - the chain ends here.
                return null;
            }
            $current = $parent;
        }
    }

    /**
     * The documents a document sits below, the nearest one first.
     *
     * @return list<NodeInterface>
     */
    public function documentAncestors(NodeInterface $document): array
    {
        if ($document->isRemoved()) {
            return [];
        }

        $cacheKey = $document->getContextPath();
        if (array_key_exists($cacheKey, $this->documentAncestorsCache)) {
            return $this->documentAncestorsCache[$cacheKey];
        }

        $sitePath = '/sites/' . $this->siteNodeNameOf($document);
        $ancestors = [];
        // The parent of the root node is null, although the interface does not say so.
        /** @var NodeInterface|null $parent */
        $parent = $document->getParent();
        while ($parent !== null && $parent->getPath() !== $sitePath) {
            if ($parent->getNodeType()->isOfType('Neos.Neos:Document')) {
                $ancestors[] = $parent;
            }
            /** @var NodeInterface|null $parent */
            $parent = $parent->getParent();
        }

        $this->documentAncestorsCache[$cacheKey] = $ancestors;

        return $ancestors;
    }

    /**
     * The chain of the ancestors of a document and the document itself, each of them with
     * the dimension values of its own variant.
     *
     * The variants of a document share their path in the content repository - the
     * dimension values are what tells them apart. The chain of the ancestors is what puts
     * the documents of one variant below the document of that variant: a document and the
     * documents below it are next to each other in the list of the documents.
     *
     * @return list<string>
     */
    public function treeKeyOf(NodeInterface $document): array
    {
        $key = [];
        foreach (array_reverse($this->documentAncestors($document)) as $ancestor) {
            $key[] = $this->variantKeyOf($ancestor);
        }
        $key[] = $this->variantKeyOf($document);

        return $key;
    }

    /**
     * The path of a node with the dimension values of its own variant.
     *
     * The dimension values of the context of a node are the values of the preset it was
     * read with - the chain of the fallback - and not the values of the node itself. The
     * values of the node are the ones that tell its variants apart.
     *
     * This is what tells two nodes apart that sit at the same path: the context path of a
     * node depends on the context it was read with, this key does not.
     */
    private function variantKeyOf(NodeInterface $node): string
    {
        return $node->getPath() . ':' . json_encode($node->getDimensions());
    }

    /**
     * The ancestors of a node, from its parent up to the document the changes belong to.
     *
     * @return list<NodeInterface>
     */
    public function ancestorsOf(NodeInterface $node, NodeInterface $document): array
    {
        if ($node->getPath() === $document->getPath()) {
            // The document is the node itself - it is not its own ancestor.
            return [];
        }

        $ancestors = [];
        foreach ($this->ancestorPathsOf($node, $document) as $path) {
            $ancestor = $this->nodeAtPath($path, $node->getContext());
            if (!$ancestor instanceof NodeInterface) {
                // The parent does not exist (any more) - the chain ends here.
                break;
            }
            $ancestors[] = $ancestor;
        }
        // The document is the farthest ancestor of every change.
        $ancestors[] = $document;

        return $ancestors;
    }

    /**
     * The paths of the ancestors of a node, from its parent up to the document.
     *
     * @return list<string>
     */
    private function ancestorPathsOf(NodeInterface $node, NodeInterface $document): array
    {
        $relativePath = substr($node->getPath(), strlen($document->getPath()));
        $segments = explode('/', trim($relativePath, '/'));
        // The node itself is not its own ancestor.
        array_pop($segments);

        $paths = [];
        $path = $document->getPath();
        foreach ($segments as $segment) {
            $path .= '/' . $segment;
            $paths[] = $path;
        }

        // The nearest ancestor comes first.
        return array_reverse($paths);
    }

    /**
     * The node at a path, as it is in the workspace of the context.
     */
    private function nodeAtPath(string $path, Context $context): ?NodeInterface
    {
        $cacheKey = $context->getWorkspaceName() . '|' . json_encode($context->getDimensions()) . '|' . $path;
        if (!array_key_exists($cacheKey, $this->ancestorCache)) {
            $node = $this->nodeDataRepository->findOneByPathInContext($path, $context);
            $this->ancestorCache[$cacheKey] = $node instanceof NodeInterface ? $node : null;
        }

        return $this->ancestorCache[$cacheKey];
    }

    /**
     * The site a document belongs to.
     *
     * The site of a document is the site whose root node is the third segment of its path. The
     * root node of a site is the home page of that site, so it belongs to it as well - the node
     * type does not tell it apart, because the type of a home page is the one of the site.
     *
     * A document that sits directly below the sites root without being the root of a site
     * belongs to no site - that is what a test run that creates pages without a site leaves
     * behind.
     */
    public function siteNodeNameOf(NodeInterface $document): string
    {
        $pathParts = explode('/', $document->getPath());
        if (count($pathParts) <= 2) {
            return '';
        }
        $siteNodeName = $pathParts[2];
        if (!array_key_exists($siteNodeName, $this->siteNodeNameCache)) {
            $this->siteNodeNameCache[$siteNodeName] = $this->siteRepository->findOneByNodeName($siteNodeName) !== null;
        }
        if (!$this->siteNodeNameCache[$siteNodeName]) {
            return '';
        }

        return $siteNodeName;
    }

    /**
     * The node as it is in the workspace the workspace under review is based on.
     *
     * The comparison is made with the base workspace and not with the live workspace: a
     * workspace can be based on another workspace, and a node that was created in that base
     * workspace is not new - it is only changed.
     *
     * The base workspace is the one of the workspace the node is looked at in and not the one
     * of the workspace of the node: a node that was not changed in the workspace under review
     * is inherited from its base workspace, and it is not a change of the workspace under
     * review.
     */
    public function baseNode(NodeInterface $node): ?NodeInterface
    {
        $workspace = $node->getContext()->getWorkspace();
        $baseWorkspaceName = $workspace->getBaseWorkspace()?->getName();
        if ($baseWorkspaceName === null) {
            return null;
        }

        $dimensions = $node->getContext()->getDimensions();

        // The variants of a node share their identifier, so the dimensions belong to the key.
        $cacheKey = $baseWorkspaceName . '|' . $node->getIdentifier() . '|' . json_encode($dimensions);
        if (array_key_exists($cacheKey, $this->baseNodeCache)) {
            return $this->baseNodeCache[$cacheKey];
        }

        $baseContext = $this->contextFactory->create([
            'workspaceName' => $baseWorkspaceName,
            'dimensions' => $dimensions,
        ]);
        $baseNode = $baseContext->getNodeByIdentifier($node->getIdentifier());

        $this->baseNodeCache[$cacheKey] = $baseNode instanceof NodeInterface ? $baseNode : null;

        return $this->baseNodeCache[$cacheKey];
    }

    /**
     * Whether the node was created in the workspace.
     */
    public function isNewInBaseWorkspace(NodeInterface $node): bool
    {
        return $this->baseNode($node) === null;
    }

    /**
     * Whether the node was moved in the workspace.
     */
    public function isMovedInBaseWorkspace(NodeInterface $node): bool
    {
        $baseNode = $this->baseNode($node);
        if ($baseNode === null) {
            return false;
        }

        return $baseNode->getPath() !== $node->getPath();
    }

    /**
     * The containers a node sat in in the workspace the workspace is based on, the nearest one
     * first.
     *
     * The chain ends below the site root, the way the breadcrumb of a document does. It
     * contains the document the node was in as well, because that document can be a different
     * one than the document the change is shown in.
     *
     * @return list<NodeInterface>
     */
    public function baseAncestorsOf(NodeInterface $node): array
    {
        $baseNode = $this->baseNode($node);
        if ($baseNode === null) {
            return [];
        }

        $siteNodeName = $this->siteNodeNameOf($baseNode);
        if ($siteNodeName === '') {
            return [];
        }

        $sitePath = '/sites/' . $siteNodeName;
        $ancestors = [];
        // The parent of the root node is null, although the interface does not say so.
        /** @var NodeInterface|null $parent */
        $parent = $baseNode->getParent();
        while ($parent !== null && $parent->getPath() !== $sitePath) {
            $ancestors[] = $parent;
            $parent = $parent->getParent();
        }

        return $ancestors;
    }

    /**
     * The context path of a node, with the dimension values of the context it was read with.
     *
     * The context path of a node depends on the context it was read with: the values of the
     * context are the values of the preset, with the chain of its fallback. The user interface
     * of Neos addresses its nodes with such a context path - so a path that is sent to the
     * interface has to carry the chain, not only the value of the node.
     */
    public function contextPathOf(NodeInterface $node): string
    {
        return NodePaths::generateContextPath(
            $node->getPath(),
            $node->getContext()->getWorkspaceName(),
            $node->getContext()->getDimensions(),
        );
    }

    /**
     * The context path that names the variant of a node: the path of the node with the
     * dimension values of the node itself.
     *
     * The values of the node are the ones that tell its variants apart - the context of the
     * node carries the chain of the fallback of the preset, which is the same for every
     * variant. So this is the path that names exactly one variant of a document.
     */
    public function variantContextPathOf(NodeInterface $node): string
    {
        return NodePaths::generateContextPath(
            $node->getPath(),
            $node->getContext()->getWorkspaceName(),
            $node->getDimensions(),
        );
    }

    /**
     * The context path of a node in the workspace the workspace of the node is based on.
     *
     * The path of a node can be different in the base workspace - a node that was moved has
     * its old path there - so the node is looked up by its identifier.
     *
     * The path is empty when the node does not exist in the base workspace - it was created
     * there.
     */
    public function contextPathInBaseWorkspace(NodeInterface $node): string
    {
        $baseNode = $this->baseNode($node);

        return $baseNode instanceof NodeInterface ? $this->contextPathOf($baseNode) : '';
    }

    /**
     * The ancestors of a node that do not exist in the published version.
     *
     * A node can only be published if its parents exist in the workspace it is published to. The
     * parents that were created in the workspace have to be published with the node, otherwise
     * the node would end up below a parent that does not exist.
     *
     * @return list<NodeInterface>
     */
    public function unpublishedAncestorsOf(NodeInterface $node): array
    {
        $ancestors = [];
        $path = $node->getParentPath();
        while ($path !== '' && $path !== '/') {
            $ancestor = $this->nodeAtPath($path, $node->getContext());
            if (!$ancestor instanceof NodeInterface) {
                break;
            }
            if ($this->isNewInBaseWorkspace($ancestor)) {
                $ancestors[] = $ancestor;
            }
            $path = $ancestor->getParentPath();
        }

        return $ancestors;
    }

    /**
     * The unpublished nodes below a node, the deepest one first.
     *
     * The children of a node that was created in the workspace are created there as well, and
     * they are unpublished with it.
     *
     * @return list<NodeInterface>
     */
    public function unpublishedDescendantsOf(NodeInterface $node): array
    {
        $pathPrefix = $node->getPath() . '/';
        $descendants = [];
        foreach ($this->publishingService->getUnpublishedNodes($node->getWorkspace()) as $candidate) {
            if (!str_starts_with($candidate->getPath(), $pathPrefix)) {
                continue;
            }
            $descendants[] = $candidate;
        }

        // The deepest node first, so that a node is never removed before its children.
        usort(
            $descendants,
            static fn (NodeInterface $left, NodeInterface $right): int => substr_count($right->getPath(), '/') <=> substr_count($left->getPath(), '/')
        );

        return $descendants;
    }

    public function clearCache(): void
    {
        $this->baseNodeCache = [];
        $this->ancestorCache = [];
        $this->siteNodeNameCache = [];
        $this->documentAncestorsCache = [];
        $this->closestDocumentCache = [];
    }
}
