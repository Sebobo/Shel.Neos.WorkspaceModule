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
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Utility\NodePaths;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\ContentContextFactory;
use Neos\Neos\Service\PublishingService;
use Shel\Neos\WorkspaceModule\ViewModel\ChangeItem;
use Shel\Neos\WorkspaceModule\ViewModel\ChangeItems;
use Shel\Neos\WorkspaceModule\ViewModel\DocumentChanges;
use Shel\Neos\WorkspaceModule\ViewModel\DocumentItem;
use Shel\Neos\WorkspaceModule\ViewModel\PendingChanges;
use Shel\Neos\WorkspaceModule\ViewModel\SiteChanges;

/**
 * The unpublished changes of a workspace, grouped by the document they belong to.
 *
 * The grouping is the expensive part of the calculation - it loads every unpublished node and
 * walks up to its document - so it is kept per workspace for the lifetime of the request. The
 * list of the documents is cheap, the diffs of one document are computed when that document
 * is opened.
 */
#[Flow\Scope('singleton')]
final class WorkspaceChangesService
{
    /**
     * The unpublished nodes of a workspace, grouped by the document they belong to.
     *
     * @var array<string, array<string, SiteChanges>> $groupedChangesCache
     */
    private array $groupedChangesCache = [];

    public function __construct(
        private readonly PublishingService $publishingService,
        private readonly ContentContextFactory $contextFactory,
        private readonly SiteRepository $siteRepository,
        private readonly NodeTreeService $nodeTreeService,
        private readonly ChangeDescriptionService $changeDescriptionService,
        private readonly DocumentDescriptionService $documentDescriptionService,
        private readonly RelativeDateService $relativeDateService,
        private readonly ChangeAuthorService $changeAuthorService,
    ) {
    }

    /**
     * The documents of the workspace that have changes, grouped by their site.
     *
     * @param array<string, list<string>> $dimensionValues the variants to show, empty for all
     * @return array<string, array{siteNodeName: string, label: string, documents: list<DocumentItem>}>
     */
    public function getDocumentsWithChanges(Workspace $workspace, array $dimensionValues = []): array
    {
        $sites = [];
        foreach ($this->groupChangesByDocument($workspace, $dimensionValues) as $siteNodeName => $siteChanges) {
            $siteKey = $siteNodeName === '' ? '__withoutSite' : $siteNodeName;
            if (!isset($sites[$siteKey])) {
                $sites[$siteKey] = [
                    'siteNodeName' => $siteNodeName,
                    'label' => $siteChanges->site?->getName() ?? '',
                    'documents' => [],
                ];
            }
            foreach ($siteChanges->documents as $documentChanges) {
                $sites[$siteKey]['documents'][] = $this->describeDocumentInList(
                    $documentChanges->document,
                    $documentChanges->changes,
                    $sites[$siteKey]['documents'],
                );
            }
        }

        return $sites;
    }

    /**
     * The description of a document of the list, with its place in the hierarchy of the
     * documents.
     *
     * @param list<NodeInterface> $changes
     * @param list<DocumentItem> $documentsOfSite the documents of the site that are already described
     */
    private function describeDocumentInList(
        NodeInterface $document,
        array $changes,
        array $documentsOfSite,
    ): DocumentItem {
        $description = $this->documentDescriptionService->describeDocument($document, $changes);

        $listedDocuments = [];
        foreach ($documentsOfSite as $documentOfSite) {
            $listedDocuments[$documentOfSite->contextPath] = true;
        }

        $ancestors = $this->nodeTreeService->documentAncestors($document);
        $level = 0;
        $nearestListedAncestor = null;
        foreach (array_reverse($ancestors) as $ancestor) {
            $ancestorContextPath = $this->nodeTreeService->contextPathOf($ancestor);
            if (isset($listedDocuments[$ancestorContextPath])) {
                $level++;
                $nearestListedAncestor = $ancestorContextPath;
            }
        }
        $parentIsInList = $ancestors !== []
            && isset($listedDocuments[$this->nodeTreeService->contextPathOf($ancestors[0])]);

        return new DocumentItem(
            contextPath: $description->contextPath,
            label: $description->label,
            icon: $description->icon,
            dimensionLabel: $description->dimensionLabel,
            pendingChanges: $description->pendingChanges,
            kind: $description->kind,
            isNew: $description->isNew,
            isDeleted: $description->isDeleted,
            isAccessible: $description->isAccessible,
            level: $level,
            parent: $nearestListedAncestor,
            parentIsInList: $parentIsInList,
            breadcrumb: $this->documentDescriptionService->missingAncestors($document, $listedDocuments),
            baseContextPath: $description->baseContextPath,
            lastChangeTimestamp: $description->lastChangeTimestamp,
            lastChangeDateTime: $description->lastChangeDateTime,
            lastChangeLabel: $description->lastChangeLabel,
        );
    }

    /**
     * The changes of one document, in the order of the content tree and with the changes they
     * depend on.
     *
     * The order is the one the changes have in the content tree: the document first, if it has a
     * change itself, then the changes below it, ordered by the index they have among their
     * siblings - the way the nodes of a tree are sorted.
     *
     * A node can only be published if its parents exist in the target workspace. The parents of
     * a node that was created in this workspace are created here as well, and they are part of
     * the changes of the document: such a parent belongs to the checkbox of its child, so that
     * a child is never published without the parent it needs.
     *
     * @param array<string, list<string>> $dimensionValues the variants to show, empty for all
     */
    public function getChangesForDocument(Workspace $workspace, NodeInterface $document, array $dimensionValues = []): ChangeItems
    {
        $changes = $this->getChangesOfDocument($workspace, $document, $dimensionValues);

        $changesByContextPath = [];
        foreach ($changes as $change) {
            $changesByContextPath[$this->nodeTreeService->contextPathOf($change)] = true;
        }

        $entries = [];
        foreach ($changes as $change) {
            $ancestors = $this->nodeTreeService->ancestorsOf($change, $document);
            $entries[] = [
                'change' => $change,
                'ancestors' => $ancestors,
                'sortKey' => $this->sortKeyOf($change, $ancestors),
                'requiredParent' => $this->requiredParentOf($ancestors, $changesByContextPath),
            ];
        }

        usort($entries, static function (array $left, array $right): int {
            return self::compareSortKeys($left['sortKey'], $right['sortKey']);
        });

        $described = [];
        $authors = $this->changeAuthorService->authorsOf($changes);
        foreach ($entries as $entry) {
            $author = $authors[$entry['change']->getIdentifier()] ?? null;
            $change = $this->changeDescriptionService->describeChange($entry['change'], $entry['ancestors'], $author);
            $requiredParent = $entry['requiredParent'];
            $described[] = new ChangeItem(
                contextPath: $change->contextPath,
                label: $change->label,
                icon: $change->icon,
                nodeTypeLabel: $change->nodeTypeLabel,
                type: $change->type,
                lastModificationDateTime: $change->lastModificationDateTime,
                lastModificationTimestamp: $change->lastModificationTimestamp,
                relativeDateTimeLabel: $this->relativeDateService->label($change->lastModificationDateTime),
                author: $change->author,
                contentChanges: $change->contentChanges,
                requiredParents: $requiredParent instanceof NodeInterface
                    ? [$this->nodeTreeService->contextPathOf($requiredParent)]
                    : [],
                ancestors: $change->ancestors,
                movedFrom: $change->movedFrom,
                previousLabel: $change->previousLabel,
                previousName: $change->previousName,
            );
        }

        return ChangeItems::fromArray($described);
    }

    /**
     * The document of the review, addressed by its context path.
     *
     * The document is looked up in the changes of the workspace and not in the content
     * repository, because a document whose change is a removal does not exist any more in the
     * workspace - it is only there as a removed node, which the content repository hides.
     *
     * The context path names the variant of the document: the path of the document and the
     * dimension values of its own variant.
     *
     * @param array<string, list<string>> $dimensionValues the variants to show, empty for all
     */
    public function findDocumentInChanges(Workspace $workspace, string $documentContextPath, array $dimensionValues = []): ?NodeInterface
    {
        try {
            $contextPath = NodePaths::explodeContextPath($documentContextPath);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $documentChanges = $this->documentChangesAtPath(
            $workspace,
            $contextPath['nodePath'],
            $contextPath['dimensions'],
            $dimensionValues,
        );

        return $documentChanges?->document;
    }

    /**
     * The unpublished nodes of a document - the changes the review shows for it.
     *
     * Only the changes below the document are looked at: the changes of the other documents
     * of the workspace do not belong to it.
     *
     * @param array<string, list<string>> $dimensionValues the variants to show, empty for all
     * @return list<NodeInterface>
     */
    public function getChangesOfDocument(Workspace $workspace, NodeInterface $document, array $dimensionValues = []): array
    {
        $documentChanges = $this->documentChangesAtPath(
            $workspace,
            $document->getPath(),
            $document->getDimensions(),
            $dimensionValues,
        );

        return $documentChanges->changes ?? [];
    }

    /**
     * The changes of the document at the given path, whose variant fits the given dimensions.
     *
     * Only the changes below the document are looked at: the review of a single document
     * does not need the changes of the other documents of the workspace.
     *
     * @param array<string, list<string>> $dimensions the dimensions of the variant that is meant
     * @param array<string, list<string>> $dimensionValues the variants to show, empty for all
     */
    private function documentChangesAtPath(
        Workspace $workspace,
        string $path,
        array $dimensions,
        array $dimensionValues,
    ): ?DocumentChanges {
        $documents = [];
        foreach ($this->groupChangesByDocument($workspace, $dimensionValues, $path) as $siteChanges) {
            foreach ($siteChanges->documents as $documentChanges) {
                $documents[] = $documentChanges;
            }
        }

        $bestMatch = null;
        $bestScore = -1;
        foreach ($documents as $documentChanges) {
            $document = $documentChanges->document;
            if ($document->getPath() !== $path) {
                continue;
            }
            if (!$this->dimensionsFit($document->getDimensions(), $dimensions)) {
                continue;
            }
            $score = $this->dimensionScore($document->getDimensions(), $dimensions);
            if ($score <= $bestScore) {
                continue;
            }
            $bestMatch = $documentChanges;
            $bestScore = $score;
        }

        return $bestMatch;
    }

    /**
     * Whether the dimensions of a node fit the dimensions that are asked for.
     *
     * A node that belongs to another variant of its document is not part of the review: the
     * values of the node have to be among the values that are asked for.
     *
     * @param array<string, list<string>> $ownDimensions
     * @param array<string, list<string>> $askedDimensions
     */
    private function dimensionsFit(array $ownDimensions, array $askedDimensions): bool
    {
        foreach ($ownDimensions as $dimensionName => $ownValues) {
            $askedValues = $askedDimensions[$dimensionName] ?? [];
            foreach ($ownValues as $ownValue) {
                if (!in_array($ownValue, $askedValues, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * How well the dimensions of a node fit the dimensions that are asked for: the variant
     * that the asked values name first is the one that is meant.
     *
     * @param array<string, list<string>> $ownDimensions
     * @param array<string, list<string>> $askedDimensions
     */
    private function dimensionScore(array $ownDimensions, array $askedDimensions): int
    {
        $score = 0;
        foreach ($askedDimensions as $dimensionName => $askedValues) {
            if (($ownDimensions[$dimensionName][0] ?? null) === ($askedValues[0] ?? null)) {
                $score++;
            }
        }

        return $score;
    }

    /**
     * The number of the changes of a workspace, by their kind.
     *
     * The count does not need the documents the changes belong to: it counts the changes
     * themselves. That is much cheaper than the grouping of the review, which walks up to
     * the document of every change.
     *
     * @param array<string, list<string>> $dimensionValues the variants to show, empty for all
     */
    public function getChangesCount(Workspace $workspace, array $dimensionValues = []): PendingChanges
    {
        $new = 0;
        $changed = 0;
        $removed = 0;
        foreach ($this->unpublishedNodes($workspace, $dimensionValues) as $node) {
            if ($node->isRemoved()) {
                $removed++;
            } elseif ($this->nodeTreeService->isNewInBaseWorkspace($node)) {
                $new++;
            } else {
                $changed++;
            }
        }

        return new PendingChanges(new: $new, changed: $changed, removed: $removed);
    }

    /**
     * The unpublished nodes of a workspace that the review shows.
     *
     * The changes of the content collections are not shown on their own: the content below
     * them is shown instead.
     *
     * @param array<string, list<string>> $dimensionValues the variants to show, empty for all
     * @param string|null $documentPath the path of a document: only the changes of that
     *                                  document and of the documents below it are returned
     * @return list<NodeInterface>
     */
    private function unpublishedNodes(Workspace $workspace, array $dimensionValues, ?string $documentPath = null): array
    {
        // The context of the variants that are shown: a node that belongs to another variant
        // of its document is not part of the review then.
        $variantContext = $dimensionValues === [] ? null : $this->contextFactory->create([
            'workspaceName' => $workspace->getName(),
            'dimensions' => $dimensionValues,
            'removedContentShown' => true,
        ]);

        $nodes = [];
        foreach ($this->publishingService->getUnpublishedNodes($workspace) as $node) {
            if ($documentPath !== null && !$this->isInDocument($node->getPath(), $documentPath)) {
                continue;
            }
            $skipCollectionChanges = $node->getNodeType()->isOfType('Neos.Neos:ContentCollection')
                && !$node->getNodeType()->isOfType('Neos.Neos:Content');
            if ($skipCollectionChanges) {
                continue;
            }
            if ($variantContext !== null && $variantContext->getNodeByIdentifier($node->getIdentifier()) === null) {
                // The node belongs to another variant of its document.
                continue;
            }

            // Filter by primary dimension value: compare the node's own dimension values
            // with the selected preset's first (primary) value for each dimension. This prevents
            // fallback matches - a German preset that falls back to English will not show English nodes.
            if ($dimensionValues !== []) {
                $nodeDimensions = $node->getDimensions();
                foreach ($nodeDimensions as $dimName => $dimValues) {
                    if (!isset($dimensionValues[$dimName])) {
                        continue;
                    }
                    // Selected preset's primary value (first in the list, possibly a fallback chain)
                    $selectedPrimary = reset($dimensionValues[$dimName]);
                    // Node's own primary dimension value
                    $nodeValue = $dimValues[0] ?? null;
                    if ($selectedPrimary !== '' && $nodeValue !== $selectedPrimary) {
                        // Node's dimension doesn't match the selected preset's primary value.
                        continue 2;
                    }
                }
            }
            $pathParts = explode('/', $node->getPath());
            if (count($pathParts) <= 2) {
                continue;
            }

            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * The document a node belongs to, which is the closest document above it.
     */
    public function findClosestDocument(NodeInterface $node): ?NodeInterface
    {
        return $this->nodeTreeService->closestDocument($node);
    }

    /**
     * A node of the workspace, addressed by its identifier.
     */
    public function findNodeInWorkspace(Workspace $workspace, string $identifier): ?NodeInterface
    {
        $context = $this->contextFactory->create(['workspaceName' => $workspace->getName()]);
        $node = $context->getNodeByIdentifier($identifier);

        return $node instanceof NodeInterface ? $node : null;
    }

    /**
     * Forgets the grouped changes, so that a change that was just published or discarded is
     * not calculated from the state before.
     */
    public function clearCache(): void
    {
        $this->groupedChangesCache = [];
        $this->nodeTreeService->clearCache();
    }

    /**
     * The key a change is ordered by: the index every node of its path has among its siblings,
     * from the document down to the node itself.
     *
     * The key of the document is the beginning of the key of every change below it, so that the
     * document comes first and the changes below it follow the order of the tree.
     *
     * @param list<NodeInterface> $ancestors the ancestors of the node, nearest first
     * @return list<int>
     */
    private function sortKeyOf(NodeInterface $node, array $ancestors): array
    {
        $sortKey = [];
        foreach (array_reverse($ancestors) as $ancestor) {
            $sortKey[] = $this->indexOf($ancestor);
        }
        $sortKey[] = $this->indexOf($node);

        return $sortKey;
    }

    /**
     * The index a node has among its siblings.
     */
    private function indexOf(NodeInterface $node): int
    {
        return (int)$node->getIndex();
    }

    /**
     * @param list<int> $left
     * @param list<int> $right
     */
    private static function compareSortKeys(array $left, array $right): int
    {
        $length = min(count($left), count($right));
        for ($position = 0; $position < $length; $position++) {
            if ($left[$position] !== $right[$position]) {
                return $left[$position] <=> $right[$position];
            }
        }

        // The shorter key belongs to the node that is higher up in the tree.
        return count($left) <=> count($right);
    }

    /**
     * The change that has to be published together with a change: the nearest ancestor that does
     * not exist in the published version, because a node can only be published if its parents
     * exist there.
     *
     * @param list<NodeInterface> $ancestors the ancestors of the node, nearest first
     * @param array<string, bool> $changesByContextPath the changes of the document
     */
    private function requiredParentOf(array $ancestors, array $changesByContextPath): ?NodeInterface
    {
        foreach ($ancestors as $ancestor) {
            if (!$this->nodeTreeService->isNewInBaseWorkspace($ancestor)) {
                continue;
            }
            if (!isset($changesByContextPath[$this->nodeTreeService->contextPathOf($ancestor)])) {
                // The ancestor is not one of the changes of the document, so there is no
                // checkbox that could be selected with the change.
                continue;
            }

            return $ancestor;
        }

        return null;
    }

    /**
     * The unpublished nodes of a workspace, grouped by the document they belong to.
     *
     * @param array<string, list<string>> $dimensionValues the variants to show, empty for all
     * @param string|null $documentPath the path of a document: only the changes of that
     *                                  document and of the documents below it are grouped
     * @return array<string, SiteChanges>
     */
    private function groupChangesByDocument(Workspace $workspace, array $dimensionValues = [], ?string $documentPath = null): array
    {
        $cacheKey = $workspace->getName() . '|' . json_encode($dimensionValues) . '|' . ($documentPath ?? '');
        if (isset($this->groupedChangesCache[$cacheKey])) {
            return $this->groupedChangesCache[$cacheKey];
        }

        // The changes of every document, keyed by the document itself: the variants of a
        // document share their identifier, but not their dimension values.
        /** @var array<string, array{document: NodeInterface, siteNodeName: string, treeKey: list<string>, changes: list<NodeInterface>}> $documents */
        $documents = [];
        foreach ($this->unpublishedNodes($workspace, $dimensionValues, $documentPath) as $node) {
            $document = $this->nodeTreeService->closestDocument($node);
            if ($document === null) {
                continue;
            }
            // The site of the document. The home page of a site belongs to that site, a
            // document that belongs to no site - which is what a test run that creates pages
            // without a site leaves behind - belongs to none.
            $siteNodeName = $this->nodeTreeService->siteNodeNameOf($document);
            // The key is the context path of the variant of the document itself - the same
            // that the list of the documents knows it by. The context path of the context the
            // document was read with is not the same: a change in a variant that has no
            // document of its own falls back to the document of another variant, and that
            // document would be in the list twice.
            $documentKey = $this->nodeTreeService->contextPathOf($document);
            if (!isset($documents[$documentKey])) {
                $documents[$documentKey] = [
                    'document' => $document,
                    'siteNodeName' => $siteNodeName,
                    // The key of the document in the tree is calculated once: the comparison of
                    // two documents asks for the keys of both of them, again and again.
                    'treeKey' => $this->nodeTreeService->treeKeyOf($document),
                    'changes' => [],
                ];
            }
            $documents[$documentKey]['changes'][] = $node;
        }

        // The documents of every site, in the order of the content tree.
        /** @var array<string, list<array{document: NodeInterface, siteNodeName: string, treeKey: list<string>, changes: list<NodeInterface>}>> $documentsOfSite */
        $documentsOfSite = [];
        foreach ($documents as $documentData) {
            $documentsOfSite[$documentData['siteNodeName']][] = $documentData;
        }
        foreach ($documentsOfSite as $siteNodeName => $siteDocuments) {
            // The documents in the order of the content tree, so that a document comes after
            // the document it sits below. The order follows the variants as well: the
            // documents of one variant are grouped below the document of that variant.
            usort(
                $siteDocuments,
                fn (array $left, array $right): int => $this->compareTreeKeys($left['treeKey'], $right['treeKey'])
            );
            $documentsOfSite[$siteNodeName] = $siteDocuments;
        }

        $grouped = [];
        foreach ($documentsOfSite as $siteNodeName => $siteDocuments) {
            $grouped[$siteNodeName] = new SiteChanges(
                site: $siteNodeName === '' ? null : $this->siteRepository->findOneByNodeName($siteNodeName),
                documents: array_map(
                    fn (array $documentData): DocumentChanges => new DocumentChanges(
                        document: $documentData['document'],
                        changes: $documentData['changes'],
                    ),
                    $siteDocuments
                ),
            );
        }

        $withoutDeletedContent = $this->withoutDeletedContent($grouped);

        $this->groupedChangesCache[$cacheKey] = $withoutDeletedContent;

        return $withoutDeletedContent;
    }

    /**
     * Whether a path is the path of a document or the path of something below it.
     */
    private function isInDocument(string $path, string $documentPath): bool
    {
        return $path === $documentPath || str_starts_with($path, $documentPath . '/');
    }

    /**
     * Compares two documents by the order of the tree.
     *
     * The keys are the chains of the ancestors of the documents: the documents that sit
     * below the same document are next to each other, and the document that is the ancestor
     * of the other one comes first.
     *
     * @param list<string> $left
     * @param list<string> $right
     */
    private function compareTreeKeys(array $left, array $right): int
    {
        $common = min(count($left), count($right));
        for ($index = 0; $index < $common; $index++) {
            $comparison = strcmp($left[$index], $right[$index]);
            if ($comparison !== 0) {
                return $comparison;
            }
        }

        // The chains are the same up to here: the shorter one is the ancestor of the other.
        return count($left) <=> count($right);
    }

    /**
     * A deleted document is one change: the content below it is not reviewed on its own.
     *
     * @param array<string, SiteChanges> $grouped
     * @return array<string, SiteChanges>
     */
    private function withoutDeletedContent(array $grouped): array
    {
        $withoutDeletedContent = [];
        foreach ($grouped as $siteNodeName => $siteChanges) {
            $documents = [];
            foreach ($siteChanges->documents as $documentChanges) {
                $changes = $documentChanges->changes;
                if ($documentChanges->document->isRemoved()) {
                    $documentIdentifier = $documentChanges->document->getIdentifier();
                    $changes = array_values(array_filter(
                        $changes,
                        static fn (NodeInterface $node): bool => $node->getIdentifier() === $documentIdentifier
                    ));
                }
                $documents[] = new DocumentChanges(
                    document: $documentChanges->document,
                    changes: $changes,
                );
            }
            $withoutDeletedContent[$siteNodeName] = new SiteChanges(
                site: $siteChanges->site,
                documents: $documents,
            );
        }

        return $withoutDeletedContent;
    }
}
