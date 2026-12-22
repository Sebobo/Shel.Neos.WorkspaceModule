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

use Neos\ContentRepository\Domain\Model\Node;
use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\Flow\Annotations as Flow;
use Shel\Neos\WorkspaceModule\ViewModel\DocumentItem;
use Shel\Neos\WorkspaceModule\ViewModel\PendingChanges;

/**
 * The description of a document of the list of the documents that have changes.
 */
#[Flow\Scope('singleton')]
final class DocumentDescriptionService
{
    public function __construct(
        private readonly NodeLabelService $nodeLabelService,
        private readonly ContentDimensionService $contentDimensionService,
        private readonly NodeTreeService $nodeTreeService,
        private readonly PreviewUriService $previewUriService,
        private readonly RelativeDateService $relativeDateService,
    ) {
    }

    /**
     * The description of a document, with the kind of its change and the documents it sits
     * below.
     *
     * @param list<NodeInterface> $changes the unpublished nodes of the document
     */
    public function describeDocument(NodeInterface $document, array $changes = []): DocumentItem
    {
        $kind = $this->kindOfDocument($document, $changes);
        $baseContextPath = $this->nodeTreeService->contextPathInBaseWorkspace($document);
        $previewUrl = $this->previewUriService->uriFor($this->nodeTreeService->contextPathOf($document));
        $lastChange = $this->newestChange($changes);

        return new DocumentItem(
            // The review addresses the document by the path of its variant: the path names
            // one variant of a document, and the review works with one variant at a time.
            contextPath: $this->nodeTreeService->variantContextPathOf($document),
            // The content module is opened with the path of the document as the interface
            // knows it - with the chain of the fallback of the preset.
            contentModuleContextPath: $this->nodeTreeService->contextPathOf($document),
            label: $document->getLabel(),
            icon: $this->nodeLabelService->iconOf($document),
            dimensionLabel: implode(', ', $this->contentDimensionService->describeDimensions($document)),
            pendingChanges: $this->countChanges($changes),
            kind: $kind,
            isNew: $kind === 'created',
            isDeleted: $kind === 'deleted',
            isAccessible: $this->isAccessible($document, $previewUrl),
            level: 0,
            parent: null,
            parentIsInList: false,
            breadcrumb: $this->breadcrumb($document),
            baseContextPath: $baseContextPath,
            lastChangeTimestamp: $lastChange?->getTimestamp(),
            lastChangeDateTime: $lastChange,
            lastChangeLabel: $this->relativeDateService->label($lastChange),
            previewUrl: $previewUrl,
            // A document that was created in the workspace has no published version - there
            // is nothing to compare it with. A document that was created and removed again
            // has none either: it never existed outside of the workspace.
            previewBaseUrl: $baseContextPath === ''
                ? null
                : $this->previewUriService->uriFor($baseContextPath),
        );
    }

    /**
     * The kind of the change of a document, for the colour of the bar at the left of its row.
     *
     * A document that was deleted is red, a document that was created is green, and a
     * document that is changed - or that has changed content - is orange.
     *
     * A document that only lost something below it is changed as well: the content of the
     * document is not the same as the published one any more.
     *
     * @param list<NodeInterface> $changes
     */
    public function kindOfDocument(NodeInterface $document, array $changes): string
    {
        if ($document->isRemoved()) {
            return 'deleted';
        }
        if ($this->nodeTreeService->isNewInBaseWorkspace($document)) {
            return 'created';
        }

        return 'edited';
    }

    /**
     * Whether the document can be seen on the website.
     *
     * A document that was deleted does not exist any more, and a document that is hidden is
     * not rendered by the frontend - the preview of it would show the page that says that
     * the page was not found.
     *
     * @param string|null $previewUrl the URI of the preview of the document
     */
    private function isAccessible(NodeInterface $document, ?string $previewUrl): bool
    {
        return !$document->isRemoved()
            && $document->isVisible()
            && $previewUrl !== null;
    }

    /**
     * The number of the changes of a document, by their kind.
     *
     * @param list<NodeInterface> $changes
     */
    public function countChanges(array $changes): PendingChanges
    {
        $new = 0;
        $changed = 0;
        $removed = 0;
        foreach ($changes as $change) {
            if ($change->isRemoved()) {
                $removed++;
            } elseif ($this->nodeTreeService->isNewInBaseWorkspace($change)) {
                $new++;
            } else {
                $changed++;
            }
        }

        return new PendingChanges(new: $new, changed: $changed, removed: $removed);
    }

    /**
     * The time of the newest change of a document.
     *
     * It is the key the documents of the list are sorted by, when the list is sorted by the
     * date of the changes instead of by the position of the documents in the tree - and the
     * date the list shows.
     *
     * The changes of the documents below it are not counted: they have a row of their own.
     *
     * @param list<NodeInterface> $changes
     */
    public function newestChange(array $changes): ?\DateTimeInterface
    {
        $newest = null;
        foreach ($changes as $change) {
            if (!$change instanceof Node) {
                continue;
            }
            $changeDate = $change->getLastModificationDateTime();
            if ($newest === null || $changeDate > $newest) {
                $newest = $changeDate;
            }
        }

        return $newest;
    }

    /**
     * The documents a document sits below, from the site down to its parent.
     *
     * @return list<string>
     */
    public function breadcrumb(NodeInterface $document): array
    {
        $labels = [];
        foreach (array_reverse($this->nodeTreeService->documentAncestors($document)) as $ancestor) {
            $labels[] = $ancestor->getLabel();
        }

        return $labels;
    }

    /**
     * The documents between a document and the nearest document of the list.
     *
     * The list shows the place of a document, as long as the document above it is in the
     * list itself. A document whose parent has no changes is named above it - the documents
     * between it and the document above it in the list, so that the way to the document is
     * complete. The documents of the list are not named again: the list shows them.
     *
     * @param array<string, bool> $listedDocuments the context paths of the documents of the list
     * @return list<string>
     */
    public function missingAncestors(NodeInterface $document, array $listedDocuments): array
    {
        $missing = [];
        foreach ($this->nodeTreeService->documentAncestors($document) as $ancestor) {
            if (isset($listedDocuments[$this->nodeTreeService->variantContextPathOf($ancestor)])) {
                // the list shows the place of the document from here on
                break;
            }
            $missing[] = $ancestor;
        }

        // the ancestors are the nearest first - the breadcrumb names them from the top down
        return array_map(
            static fn (NodeInterface $ancestor): string => $ancestor->getLabel(),
            array_reverse($missing)
        );
    }
}
