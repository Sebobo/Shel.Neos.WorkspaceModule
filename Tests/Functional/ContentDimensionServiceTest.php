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
use Shel\Neos\WorkspaceModule\Service\ContentDimensionService;

/**
 * The tests of the description of the variants of a document.
 */
class ContentDimensionServiceTest extends WorkspaceTestCase
{
    private ContentDimensionService $contentDimensionService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->contentDimensionService = $this->getObject(ContentDimensionService::class);
    }

    #[Test]
    public function theVariantOfADocumentIsNamedByThePresetOfItsValue(): void
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);

        $labels = $this->contentDimensionService->describeDimensions($home);

        self::assertCount(1, $labels);
        // The value of the variant is not the name of it - the name is the label of the
        // preset the value belongs to.
        self::assertNotSame('en_US', $labels[0]);
        self::assertNotSame('', $labels[0]);
    }

    #[Test]
    public function theVariantOfADocumentIsNamedByThePresetOfItsValueWithAFallbackChain(): void
    {
        $variantContext = $this->contextOfASecondVariant();
        if ($variantContext === null) {
            self::markTestSkipped('The installation has no dimension with a second value.');
        }

        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $variantHome = $home->createVariantForContext($variantContext);
        $this->persistenceManager->persistAll();

        $labels = $this->contentDimensionService->describeDimensions($variantHome);

        self::assertCount(1, $labels);
        // The preset of the value holds more than one value - the core finds it only when
        // the values of the preset are exactly the ones that are asked for.
        self::assertNotSame('en_UK', $labels[0]);
        self::assertNotSame('', $labels[0]);
    }
}
