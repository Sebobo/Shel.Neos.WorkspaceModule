<?php

/*
 * This file is part of the Shel.Neos.WorkspaceModule package.
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

declare(strict_types=1);

namespace Shel\Neos\WorkspaceModule\ViewModel;

use Neos\Flow\Annotations as Flow;

/**
 * A document of the list of the documents that have changes.
 *
 * @internal for communication within the workspace module only
 */
#[Flow\Proxy(false)]
final readonly class DocumentItem
{
    /**
     * @param list<string> $breadcrumb the documents the document sits below, from the site down to its parent
     * @param string $contextPath the path of the variant of the document, as the review addresses it
     * @param string $contentModuleContextPath the path of the document as the content module knows it,
     *                                           with the chain of the fallback of the preset
     * @param int|null $lastChangeTimestamp the time of the newest change of the document, as a timestamp - the sort key of the document
     * @param \DateTimeInterface|null $lastChangeDateTime the time of the newest change of the document
     * @param string|null $lastChangeLabel the time of the newest change of the document, in words
     */
    public function __construct(
        public string $contextPath,
        public string $contentModuleContextPath,
        public string $label,
        public ?string $icon,
        public string $dimensionLabel,
        public PendingChanges $pendingChanges,
        public string $kind,
        public bool $isNew,
        public bool $isDeleted,
        public bool $isAccessible,
        public int $level,
        public ?string $parent,
        public bool $parentIsInList,
        public array $breadcrumb,
        public string $baseContextPath,
        public ?int $lastChangeTimestamp = null,
        public ?\DateTimeInterface $lastChangeDateTime = null,
        public ?string $lastChangeLabel = null,
        public ?string $previewUrl = null,
        public ?string $previewBaseUrl = null,
    ) {
    }
}
