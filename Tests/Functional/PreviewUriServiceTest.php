<?php

/*
 * This file is part of the Shel.Neos.WorkspaceModule package.
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

declare(strict_types=1);

namespace Shel\Neos\WorkspaceModule\Tests\Functional;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use PHPUnit\Framework\Attributes\Test;
use Shel\Neos\WorkspaceModule\Service\PreviewUriService;

/**
 * The tests of the URI of the preview of a document.
 */
class PreviewUriServiceTest extends WorkspaceTestCase
{
    private PreviewUriService $previewUriService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previewUriService = $this->getObject(PreviewUriService::class);
    }

    #[Test]
    public function thePreviewOfADocumentIsAddressedByItsContextPath(): void
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);

        self::assertSame(
            'http://localhost/neos/workspace-review/preview?node=' . rawurlencode($home->getContextPath()),
            $this->previewUriService->uriFor($home->getContextPath())
        );
    }

    #[Test]
    public function thereIsNoPreviewOfADocumentWithoutAContextPath(): void
    {
        // A document that does not exist in the workspace has no context path - and a route
        // for an empty node is no preview of a document.
        self::assertNull($this->previewUriService->uriFor(''));
    }
}
