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
use Shel\Neos\WorkspaceModule\Service\WorkspaceChangesService;

/**
 * The tests of the grouping of the unpublished changes by the document they belong to.
 */
class WorkspaceChangesServiceTest extends WorkspaceTestCase
{
    private WorkspaceChangesService $workspaceChangesService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspaceChangesService = $this->getObject(WorkspaceChangesService::class);
    }

    #[Test]
    public function aWorkspaceWithoutChangesHasNoDocuments(): void
    {
        $this->workspaceChangesService->clearCache();
        $documents = $this->workspaceChangesService->getDocumentsWithChanges($this->testWorkspace());

        self::assertSame([], $documents);
    }

    #[Test]
    public function theDocumentWithAChangeIsInTheList(): void
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $home->setProperty('title', 'A new title');
        $this->persistenceManager->persistAll();
        $this->workspaceChangesService->clearCache();

        $documents = $this->workspaceChangesService->getDocumentsWithChanges($this->testWorkspace());

        self::assertCount(1, $documents);
        $site = array_values($documents)[0];
        self::assertSame($this->siteNodeName, $site['siteNodeName']);
        self::assertCount(1, $site['documents']);
        self::assertSame('A new title', $site['documents'][0]->label);
    }

    #[Test]
    public function onlyTheDocumentsWithChangesAreInTheList(): void
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $home->setProperty('title', 'A new title');
        $this->persistenceManager->persistAll();
        $this->workspaceChangesService->clearCache();

        $documents = $this->workspaceChangesService->getDocumentsWithChanges($this->testWorkspace());

        self::assertCount(1, $documents);
        $site = array_values($documents)[0];
        self::assertCount(1, $site['documents']);
        self::assertSame('A new title', $site['documents'][0]->label);
    }

    #[Test]
    public function aDocumentThatWasCreatedInTheWorkspaceIsInTheList(): void
    {
        $site = $this->nodeInTestWorkspace('/sites/' . $this->siteNodeName);
        self::assertInstanceOf(NodeInterface::class, $site);
        $site->createNode('new-page', $this->nodeTypeManager->getNodeType('Acme.Demo:Page'));
        $this->persistenceManager->persistAll();
        $this->workspaceChangesService->clearCache();

        $documents = $this->workspaceChangesService->getDocumentsWithChanges($this->testWorkspace());

        self::assertCount(1, $documents);
        $siteData = array_values($documents)[0];
        self::assertCount(1, $siteData['documents']);
        self::assertSame('created', $siteData['documents'][0]->kind);
        self::assertTrue($siteData['documents'][0]->isNew);
    }

    #[Test]
    public function aDocumentThatWasDeletedInTheWorkspaceIsInTheList(): void
    {
        $aboutUs = $this->nodeInTestWorkspace($this->sitePath('/about-us'));
        self::assertInstanceOf(NodeInterface::class, $aboutUs);
        $aboutUs->remove();
        $this->persistenceManager->persistAll();
        $this->workspaceChangesService->clearCache();

        $documents = $this->workspaceChangesService->getDocumentsWithChanges($this->testWorkspace());

        self::assertCount(1, $documents);
        $site = array_values($documents)[0];
        self::assertCount(1, $site['documents']);
        self::assertSame('deleted', $site['documents'][0]->kind);
        self::assertTrue($site['documents'][0]->isDeleted);
    }

    #[Test]
    public function theChangesOfADocumentAreInTheOrderOfTheContentTree(): void
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $home->setProperty('title', 'A new title');
        $text = $home->getNode('main')->getNode('text');
        self::assertInstanceOf(NodeInterface::class, $text);
        $text->setProperty('text', 'A new text');
        $this->persistenceManager->persistAll();
        $this->workspaceChangesService->clearCache();

        $changes = $this->workspaceChangesService->getChangesForDocument($this->testWorkspace(), $home);

        self::assertCount(2, $changes);
        $changes = $changes->items;
        // The document comes first, the text below it comes after it.
        self::assertSame('A new title', $changes[0]->label);
        self::assertSame('A new text', $changes[1]->label);
    }

    #[Test]
    public function aChangeThatNeedsItsParentSaysSo(): void
    {
        $site = $this->nodeInTestWorkspace('/sites/' . $this->siteNodeName);
        self::assertInstanceOf(NodeInterface::class, $site);
        $newDocument = $site->createNode('new-page', $this->nodeTypeManager->getNodeType('Acme.Demo:Page'));
        // The page has a collection "main" that is created with it.
        $main = $newDocument->getNode('main');
        self::assertInstanceOf(NodeInterface::class, $main);
        $main->createNode('text', $this->nodeTypeManager->getNodeType('Acme.Demo:Text'));
        $this->persistenceManager->persistAll();
        $this->workspaceChangesService->clearCache();

        $changes = $this->workspaceChangesService->getChangesForDocument($this->testWorkspace(), $newDocument);

        $changesWithRequiredParents = [];
        foreach ($changes->items as $change) {
            if ($change->requiredParents !== []) {
                $changesWithRequiredParents[] = $change;
            }
        }

        self::assertNotSame([], $changesWithRequiredParents, 'The text needs the collection it is in.');
    }

    #[Test]
    public function theDocumentsAreNestedLikeTheyAreInTheContentTree(): void
    {
        // The three documents below the home page are changed, the home page itself is not.
        foreach (['team' => 'The new team', 'services' => 'The new services', 'contact' => 'The new contact'] as $nodeName => $title) {
            $document = $this->nodeInTestWorkspace($this->sitePath('/home/' . $nodeName));
            self::assertInstanceOf(NodeInterface::class, $document);
            $document->setProperty('title', $title);
        }
        $this->persistenceManager->persistAll();
        $this->workspaceChangesService->clearCache();

        $documents = $this->workspaceChangesService->getDocumentsWithChanges($this->testWorkspace());
        $site = array_values($documents)[0];
        $documentsOfSite = $site['documents'];

        self::assertCount(3, $documentsOfSite);
        foreach ($documentsOfSite as $document) {
            // The documents sit below the home page, which is not in the list of the documents
            // with changes - so the home page is named above them.
            self::assertStringStartsWith('The new ', $document->label);
            self::assertSame(0, $document->level);
            self::assertFalse($document->parentIsInList);
            self::assertSame(['Home'], $document->breadcrumb);
        }
    }

    #[Test]
    public function theBreadcrumbNamesOnlyTheDocumentsThatAreNotInTheList(): void
    {
        // The home page is changed and in the list of the documents, the document below it is
        // not, and the document below that one is.
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $home->setProperty('title', 'The new home');

        $team = $this->nodeInTestWorkspace($this->sitePath('/home/team'));
        self::assertInstanceOf(NodeInterface::class, $team);
        $child = $team->createNode('child', $this->nodeTypeManager->getNodeType('Acme.Demo:Page'));
        $child->setProperty('title', 'The new child');

        $this->persistenceManager->persistAll();
        $this->workspaceChangesService->clearCache();

        $documents = $this->workspaceChangesService->getDocumentsWithChanges($this->testWorkspace());
        $site = array_values($documents)[0];

        $breadcrumbs = [];
        foreach ($site['documents'] as $document) {
            $breadcrumbs[$document->label] = $document->breadcrumb;
        }

        // The home page is in the list - the list shows its place, so it is not named again.
        self::assertSame([], $breadcrumbs['The new home']);
        // The document below the home page is not in the list - it is named above the document.
        self::assertSame(['Team'], $breadcrumbs['The new child']);
    }

    #[Test]
    public function aDocumentIsOnlyOnceInTheListOfTheDocuments(): void
    {
        $variantContext = $this->contextOfASecondVariant();
        if ($variantContext === null) {
            self::markTestSkipped('The installation has no dimension with a second value.');
        }

        // The home page is changed in the variant of the installation, its content is changed
        // in another one. The other variant has no document of its own - the list of the
        // documents must show the home page once, not twice.
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $home->setProperty('title', 'A new title');

        $text = $home->getNode('main');
        self::assertInstanceOf(NodeInterface::class, $text);
        $textOfTheVariant = $text->getNode('text');
        self::assertInstanceOf(NodeInterface::class, $textOfTheVariant);
        $variantText = $textOfTheVariant->createVariantForContext($variantContext);
        $variantText->setProperty('text', 'Another text');

        $this->persistenceManager->persistAll();
        $this->workspaceChangesService->clearCache();

        $documents = $this->workspaceChangesService->getDocumentsWithChanges($this->testWorkspace());
        $site = array_values($documents)[0];
        $contextPaths = array_column($site['documents'], 'contextPath');

        self::assertSame(
            count($contextPaths),
            count(array_unique($contextPaths)),
            'every document is in the list once'
        );
        self::assertCount(1, $site['documents']);
    }

    #[Test]
    public function theDocumentsOfAVariantAreGroupedBelowTheDocumentOfThatVariant(): void
    {
        $variantContext = $this->contextOfASecondVariant();
        if ($variantContext === null) {
            self::markTestSkipped('The installation has no dimension with a second value.');
        }

        // The home page and the page below it are changed in the variant of the installation
        // and in a second one.
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $team = $this->nodeInTestWorkspace($this->sitePath('/home/team'));
        self::assertInstanceOf(NodeInterface::class, $team);
        $home->setProperty('title', 'A new title');
        $team->setProperty('title', 'A new team');

        $liveHome = $this->nodeInLiveWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $liveHome);
        $liveTeam = $this->nodeInLiveWorkspace($this->sitePath('/home/team'));
        self::assertInstanceOf(NodeInterface::class, $liveTeam);
        $variantHome = $liveHome->createVariantForContext($variantContext);
        $variantTeam = $liveTeam->createVariantForContext($variantContext);
        $variantHome->setProperty('title', 'Another new title');
        $variantTeam->setProperty('title', 'Another new team');

        $this->persistenceManager->persistAll();
        $this->workspaceChangesService->clearCache();

        $documents = $this->workspaceChangesService->getDocumentsWithChanges($this->testWorkspace());
        $site = array_values($documents)[0];
        $documentsOfSite = $site['documents'];

        // The home page and the document below it, in the variant of the installation and in
        // the other one.
        self::assertCount(4, $documentsOfSite);

        // A document follows the document it sits below - and the document it sits below is
        // the one of its own variant.
        foreach ($documentsOfSite as $index => $document) {
            if ($document->parent === null) {
                continue;
            }
            $positionOfParent = array_search(
                $document->parent,
                array_column($documentsOfSite, 'contextPath'),
                true
            );
            self::assertIsInt($positionOfParent, 'the document the one sits below is in the list');
            self::assertSame(
                $positionOfParent + 1,
                $index,
                'the document below a document follows the document of its own variant'
            );
            self::assertSame(1, $document->level);
        }
    }

    #[Test]
    public function theChangesOfADocumentAreTheChangesBelowIt(): void
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $home->setProperty('title', 'A new title');

        // The change of another document does not belong to the home page.
        $aboutUs = $this->nodeInTestWorkspace($this->sitePath('/about-us'));
        self::assertInstanceOf(NodeInterface::class, $aboutUs);
        $aboutUs->setProperty('title', 'Another new title');

        $this->persistenceManager->persistAll();
        $this->workspaceChangesService->clearCache();

        $changes = $this->workspaceChangesService->getChangesForDocument($this->testWorkspace(), $home);

        self::assertCount(1, $changes);
        self::assertSame('A new title', $changes->items[0]->label);
    }

    #[Test]
    public function theVariantsOfADocumentAreToldApart(): void
    {
        $variantContext = $this->contextOfASecondVariant();
        if ($variantContext === null) {
            self::markTestSkipped('The installation has no dimension with a second value.');
        }

        // The home page is changed in the variant of the installation and in a second one.
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $home->setProperty('title', 'A new title');

        $liveHome = $this->nodeInLiveWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $liveHome);
        $variantHome = $liveHome->createVariantForContext($variantContext);
        $variantHome->setProperty('title', 'Another new title');

        $this->persistenceManager->persistAll();
        $this->workspaceChangesService->clearCache();

        $documents = $this->workspaceChangesService->getDocumentsWithChanges($this->testWorkspace());
        $site = array_values($documents)[0];
        $documentsOfSite = $site['documents'];

        // Both variants of the home page are in the list, each with its own context path.
        self::assertCount(2, $documentsOfSite);
        self::assertNotSame($documentsOfSite[0]->contextPath, $documentsOfSite[1]->contextPath);

        // The context path of a variant finds the document of that variant - and the changes
        // that belong to it.
        foreach ($documentsOfSite as $document) {
            $found = $this->workspaceChangesService->findDocumentInChanges(
                $this->testWorkspace(),
                $document->contextPath,
            );
            self::assertInstanceOf(NodeInterface::class, $found);

            $changes = $this->workspaceChangesService->getChangesForDocument($this->testWorkspace(), $found);
            self::assertCount(1, $changes);
            self::assertSame($document->label, $changes->items[0]->label);
        }
    }

    #[Test]
    public function theNumberOfTheChangesIsCountedByTheirKind(): void
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $home->setProperty('title', 'A new title');

        $aboutUs = $this->nodeInTestWorkspace($this->sitePath('/about-us'));
        self::assertInstanceOf(NodeInterface::class, $aboutUs);
        $aboutUs->remove();

        $site = $this->nodeInTestWorkspace('/sites/' . $this->siteNodeName);
        self::assertInstanceOf(NodeInterface::class, $site);
        $site->createNode('new-page', $this->nodeTypeManager->getNodeType('Acme.Demo:Page'));

        $this->persistenceManager->persistAll();
        $this->workspaceChangesService->clearCache();

        $pendingChanges = $this->workspaceChangesService->getChangesCount($this->testWorkspace());

        self::assertSame(1, $pendingChanges->new);
        self::assertSame(1, $pendingChanges->changed);
        // The page that was removed and the text below it are two changes.
        self::assertSame(2, $pendingChanges->removed);
        self::assertSame(4, $pendingChanges->total);
    }
}
