<?php

namespace Shel\Neos\WorkspaceModule\Tests\Functional;

use GuzzleHttp\Psr7\Uri;
use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\NodeDataRepository;
use Neos\Flow\I18n\Translator;
use Neos\Flow\ResourceManagement\ResourceManager;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\AccountRepository;
use Neos\Flow\Security\Context;
use Neos\Media\Domain\Model\Asset;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Repository\DomainRepository;
use Neos\Neos\Utility\User as UserUtility;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Shel\Neos\WorkspaceModule\Service\WorkspaceChangesService;

/**
 * The tests of the actions of the review.
 *
 * They talk to the module over http, the way the browser does: a request goes through the
 * routing, the mapping of the arguments, the policy of the method and the rendering of the
 * answer. What the customer sees is the effect of the action on the content - that is what
 * these tests check.
 *
 * A request clears the state of the persistence manager when it is done - the state of a
 * request is the state of a request. The changes of the tests are therefore made after the
 * review is opened, so that the content repository holds them in the state of the request
 * that acts on them.
 */
class ReviewActionsTest extends WorkspaceTestCase
{
    protected $testableSecurityEnabled = true;

    private WorkspaceChangesService $workspaceChangesService;
    private NodeDataRepository $nodeDataRepository;
    private ResourceManager $resourceManager;
    private AssetRepository $assetRepository;

    /**
     * The identifier of the session of the browser.
     */
    private ?string $session = null;

    /**
     * The token that every request of the browser carries.
     */
    private ?string $csrfToken = null;

    /**
     * The number of the accounts of the test - every account needs its own name.
     */
    private int $accounts = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspaceChangesService = $this->getObject(WorkspaceChangesService::class);
        $this->nodeDataRepository = $this->getObject(NodeDataRepository::class);
        $this->resourceManager = $this->getObject(ResourceManager::class);
        $this->assetRepository = $this->getObject(AssetRepository::class);
        // The answers of the module are fragments - a redirect would hide them.
        $this->browser->setFollowRedirects(false);
    }

    /**
     * The content of the tests is created with a user, because the content repository asks
     * the privileges of the user before it writes.
     */
    protected function setUpContent(): void
    {
        $this->authenticateAs(['Neos.Neos:Editor']);
        $this->createContentInLiveWorkspace();
    }

    #[Test]
    public function theOverviewCountsTheChangesOfTheWorkspaces(): void
    {
        $this->openReview();
        $this->changeTheTitleOfTheHomePage('A new title');
        $this->removeTheAboutUsPage();

        // The overview shows the personal workspace of the user next to the other ones.
        $account = $this->securityContext->getAccount();
        $personalWorkspace = new Workspace(
            UserUtility::getPersonalWorkspaceNameForUsername($account->getAccountIdentifier()),
            $this->liveWorkspace(),
        );
        $this->workspaceRepository->add($personalWorkspace);
        $this->persistenceManager->persistAll();

        $response = $this->request('getChanges', ['@format' => 'json']);
        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));

        $answer = json_decode((string)$response->getBody(), true);
        self::assertIsArray($answer);
        self::assertSame(
            // The page that was removed and the text below it are two changes.
            ['new' => 0, 'changed' => 1, 'removed' => 2, 'total' => 3],
            $answer['changesByWorkspace']['test'] ?? null,
            'the overview counts the changes of the workspace'
        );
    }

    #[Test]
    public function theLinkToTheContentModulePointsToTheContentModule(): void
    {
        $this->openReview();
        $home = $this->changeTheTitleOfTheHomePage('A new title');

        $response = $this->request('documentChanges', ['document' => $home->getContextPath()]);
        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));

        // The link opens the content module with the document - the node is the argument of
        // the module, and it is encoded, so that the path of the node stays intact.
        $body = (string)$response->getBody();
        self::assertStringContainsString('neos/content?node=', $body);
        self::assertStringContainsString(rawurlencode($home->getContextPath()), $body);

        // The document is addressed with the chain of the fallback of the preset: that is
        // how the interface knows its nodes. Which values the chain has, depends on the
        // installation - the preset of the default language can have a fallback or not.
        $node = rawurldecode($this->nodeArgumentOfTheContentModuleLink($body));
        self::assertStringStartsWith($home->getPath() . '@test;', $node);
        foreach ($home->getContext()->getDimensions() as $dimensionName => $dimensionValues) {
            self::assertStringContainsString(
                $dimensionName . '=' . implode(',', $dimensionValues),
                $node
            );
        }
    }

    #[Test]
    public function theReviewShowsTheDocumentsAndTheirChanges(): void
    {
        $this->changeTheTitleOfTheHomePage('A new title');
        $this->openReview();

        // The list of the documents holds the document with the change.
        $documents = $this->documentsOfTheReview();
        self::assertContains($this->contextPathOfTheHomePage(), $documents);

        // The changes of the document hold the change.
        $changes = $this->changesOfTheDocument($this->contextPathOfTheHomePage());
        self::assertContains($this->contextPathOfTheHomePage(), $changes);
    }

    #[Test]
    public function theReviewHasAButtonBackToTheWorkspaces(): void
    {
        $this->openReview();

        $body = (string)$this->request('show')->getBody();

        // The button stands at the top of the review and goes back to the overview.
        self::assertStringContainsString('workspace-review-back', $body);
        self::assertStringContainsString('moduleArguments%5B%40action%5D=index', $body);
    }

    #[Test]
    public function theReviewOfAWorkspaceBasedOnAnotherWorkspacePointsToThatWorkspace(): void
    {
        $baseWorkspace = new Workspace('base-topic', $this->liveWorkspace());
        $baseWorkspace->setTitle('Base topic');
        $topicWorkspace = new Workspace('topic-test', $baseWorkspace);
        $topicWorkspace->setTitle('Topic');
        $this->workspaceRepository->add($baseWorkspace);
        $this->workspaceRepository->add($topicWorkspace);
        $this->persistenceManager->persistAll();

        $response = $this->request('show', ['workspace' => 'topic-test']);
        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));

        $body = (string)$response->getBody();
        self::assertStringContainsString('workspace-review-base-workspace', $body);
        self::assertStringContainsString('Base topic', $body);
        self::assertStringContainsString('workspace-review-to-base-workspace', $body);
        self::assertStringContainsString('workspace%5D=base-topic', $body);
    }

    #[Test]
    public function theReviewOfAWorkspaceBasedOnLiveDoesNotPointToAnotherWorkspace(): void
    {
        $body = (string)$this->request('show')->getBody();

        self::assertStringNotContainsString('workspace-review-base-workspace', $body);
        self::assertStringNotContainsString('workspace-review-to-base-workspace', $body);
    }

    #[Test]
    public function theReviewHasAButtonToResetTheSelection(): void
    {
        $this->openReview();

        $body = (string)$this->request('show')->getBody();

        // The button stands at the left of the buttons that publish and discard.
        self::assertStringContainsString('resetSelectionButton', $body);
        self::assertMatchesRegularExpression('/<button[^>]*workspace-review-reset[^>]*>/', $body);
        // Without a selection there is nothing to reset.
        self::assertMatchesRegularExpression('/<button[^>]*workspace-review-reset[^>]*disabled="disabled"/', $body);
    }

    #[Test]
    public function theButtonThatDiscardsComesBeforeTheButtonThatPublishes(): void
    {
        $this->openReview();

        $body = (string)$this->request('show')->getBody();

        $discard = strpos($body, 'discardComboButton');
        $publish = strpos($body, 'publishComboButton');
        self::assertIsInt($discard);
        self::assertIsInt($publish);
        self::assertLessThan($publish, $discard);
    }

    #[Test]
    public function theButtonsOfTheFooterSayWhatTheyDo(): void
    {
        $this->openReview();

        $body = (string)$this->request('show')->getBody();

        // The title of a button says what happens when it is pressed - the label says it in
        // short. The publish button says where the changes go.
        self::assertStringContainsString(
            'title="' . $this->titleOfTheButton('review.publishDocumentTitle', ['live']) . '"',
            $body
        );
        self::assertStringContainsString(
            'title="' . $this->titleOfTheButton('review.discardDocumentTitle') . '"',
            $body
        );
        // The menu of the buttons holds the other options, and they say what they do, too.
        self::assertStringContainsString(
            'title="' . $this->titleOfTheButton('review.publishAllTitle', ['test']) . '"',
            $body
        );
        self::assertStringContainsString(
            'title="' . $this->titleOfTheButton('review.discardAllTitle', ['test']) . '"',
            $body
        );
    }

    #[Test]
    public function aChangedAssetIsShownWithALinkToTheFile(): void
    {
        $this->openReview();
        $shop = $this->nodeInTestWorkspace($this->sitePath('/shop'));
        self::assertInstanceOf(NodeInterface::class, $shop);
        $shop->setProperty('asset', $this->createAsset());
        $this->persistenceManager->persistAll();
        $this->refreshTheContent();

        $response = $this->request('documentChanges', ['document' => $this->documentInTheReview('/shop')]);

        // The link to the file of the asset is built with the resource of the asset - a path
        // would be a string and the resource is an object.
        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        self::assertStringContainsString('example.txt', (string)$response->getBody());
    }

    #[Test]
    public function theButtonOfAChangeSaysWhereTheChangeGoes(): void
    {
        $this->openReview();
        $home = $this->changeTheTitleOfTheHomePage('A new title');

        $response = $this->request('documentChanges', ['document' => $home->getContextPath()]);
        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));

        self::assertStringContainsString(
            'title="' . $this->titleOfTheButton('review.publishChange', ['live']) . '"',
            (string)$response->getBody()
        );
    }

    #[Test]
    public function theDocumentsOfTheReviewShowWhenTheyWereChangedLast(): void
    {
        $this->openReview();
        $this->changeTheTitleOfTheHomePage('A new title');
        $this->refreshTheContent();

        $tree = (string)$this->request('documentTree')->getBody();

        // The time of the newest change of a document stands next to its name.
        self::assertSame(
            1,
            preg_match('/class="workspace-review-document-date"[^>]*>[^<]+</', $tree),
            'the document shows the time of its last change'
        );
    }

    #[Test]
    public function theReviewOffersTheOrderOfTheDocumentsAndOfTheirChanges(): void
    {
        $this->openReview();
        $this->changeTheTitleOfTheHomePage('A new title');
        $this->refreshTheContent();

        // The order is chosen in the header of the review.
        $review = (string)$this->request('show')->getBody();
        self::assertStringContainsString('data-role="sort-switcher"', $review);
        self::assertStringContainsString('data-sort-mode="date"', $review);

        // The list of the documents can be ordered by the date of the changes.
        $tree = (string)$this->request('documentTree')->getBody();
        self::assertMatchesRegularExpression('/data-timestamp="\d+"/', $tree);

        // The changes of the document can be ordered by the date as well.
        $changes = (string)$this->request('documentChanges', [
            'document' => $this->documentInTheReview('/home'),
        ])->getBody();
        self::assertMatchesRegularExpression('/data-timestamp="\d+"/', $changes);
    }

    #[Test]
    public function theTitleOfTheButtonNamesTheWorkspaceTheChangesGoTo(): void
    {
        $this->openReview();
        // The workspace has a name that a human does not know it by.
        $live = $this->liveWorkspace();
        $live->setTitle('Published');
        $this->persistenceManager->persistAll();

        $body = (string)$this->request('show')->getBody();

        // The title of the workspace is the name in the title of the button - not its
        // technical name.
        self::assertStringContainsString(
            'title="' . $this->titleOfTheButton('review.publishDocumentTitle', ['Published']) . '"',
            $body
        );
        self::assertStringNotContainsString(
            'title="' . $this->titleOfTheButton('review.publishDocumentTitle', ['live']) . '"',
            $body
        );
    }

    /**
     * The preview of a document is loaded from the host of the review - even when the site
     * of the document is reached on another host.
     */
    #[Test]
    public function thePreviewOfADocumentIsLoadedFromTheHostOfTheReview(): void
    {
        $this->authenticateAs(['Neos.Neos:Editor']);

        // The site of the tests is moved to another host, so that the preview of its
        // documents could not be loaded from the host of the site.
        $domain = $this->domainRepository->findOneByHostname($this->siteHostName);
        self::assertInstanceOf(Domain::class, $domain);
        $domain->setHostname('other-site.test');
        $this->domainRepository->update($domain);
        $this->persistenceManager->persistAll();

        $this->openReview();
        $this->changeTheTitleOfTheHomePage('A new title');
        $this->refreshTheContent();

        $response = $this->request('documentChanges', ['document' => $this->documentInTheReview('/home')]);
        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        self::assertSame(
            1,
            preg_match('/data-preview-url="([^"]+)"/', (string)$response->getBody(), $matches),
            'the changes carry the preview of the document: ' . mb_substr(
                (string)$response->getBody(),
                0,
                1200
            )
        );
        $previewUrl = html_entity_decode($matches[1] ?? '');
        self::assertStringStartsWith('http://localhost/neos/workspace-review/preview?node=', $previewUrl);
        self::assertStringNotContainsString('other-site.test', $previewUrl);

        // The preview is answered on the host of the review - with the session of the review.
        // The page itself is not rendered in the tests: the node types of the tests have no
        // Fusion prototype, so the frontend preview of Neos fails the same way.
        $previewPath = str_replace('http://localhost', '', $previewUrl);
        $response = $this->directRequest((string)$previewPath);
        self::assertNotSame(404, $response->getStatusCode(), 'the preview did not find the document');
        self::assertSame('', $response->getHeaderLine('Location'), 'the preview asked for a login');

        // The request has the user of the review: the controller of the module is not one of
        // the controllers the patterns of the token of the backend match, so the pattern of
        // the module has to make the token active - without it, the request has no token at
        // all and the preview is answered with an error.
        $providers = array_map(
            static fn ($token) => $token->getAuthenticationProviderName(),
            $this->getObject(Context::class)->getAuthenticationTokens()
        );
        self::assertContains('Neos.Neos:Backend', $providers, 'the token of the backend is not active for the preview');
    }

    /**
     * The path of the document with the given path, as the review knows it.
     *
     * The path of the review carries the dimensions of the variant that is shown - the
     * browser sends it back with the request for the changes of the document.
     */
    private function documentInTheReview(string $nodePath): string
    {
        foreach ($this->documentsOfTheReview() as $document) {
            if (str_starts_with($document, $this->sitePath($nodePath) . '@')) {
                return $document;
            }
        }

        self::fail(sprintf('the review does not hold the document "%s"', $nodePath));
    }

    #[Test]
    public function aSingleChangeIsPublishedToTheLiveWorkspace(): void
    {
        $this->openReview();
        $home = $this->changeTheTitleOfTheHomePage('A new title');

        $response = $this->post('publishChange', ['node' => $home->getContextPath()]);

        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        $this->refreshTheContent();

        $published = $this->nodeInLiveWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $published);
        self::assertSame('A new title', $published->getProperty('title'));

        // The change is gone - the document has no change any more.
        self::assertSame([], $this->documentsWithChanges());
    }

    #[Test]
    public function aSingleChangeIsDiscarded(): void
    {
        $this->openReview();
        $home = $this->changeTheTitleOfTheHomePage('A new title');

        $response = $this->post('discardChange', ['node' => $home->getContextPath()]);

        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        $this->refreshTheContent();

        // The document is the published one again.
        $discarded = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $discarded);
        self::assertSame('Home', $discarded->getProperty('title'));

        $published = $this->nodeInLiveWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $published);
        self::assertSame('Home', $published->getProperty('title'));
    }

    #[Test]
    public function allTheChangesOfADocumentArePublished(): void
    {
        $this->openReview();
        $home = $this->changeTheTitleOfTheHomePage('A new title');
        $this->changeTheTextOfTheHomePage('A new text');

        $response = $this->post('publishDocument', ['document' => $home->getContextPath()]);

        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        $this->refreshTheContent();

        // The title and the text of the document are published - not only one of them.
        $published = $this->nodeInLiveWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $published);
        self::assertSame('A new title', $published->getProperty('title'));
        $publishedText = $published->getNode('main')->getNode('text');
        self::assertInstanceOf(NodeInterface::class, $publishedText);
        self::assertSame('A new text', $publishedText->getProperty('text'));

        self::assertSame([], $this->documentsWithChanges());
    }

    #[Test]
    public function allTheChangesOfADocumentAreDiscarded(): void
    {
        $this->openReview();
        $home = $this->changeTheTitleOfTheHomePage('A new title');
        $this->changeTheTextOfTheHomePage('A new text');

        $response = $this->post('discardDocument', ['document' => $home->getContextPath()]);

        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        $this->refreshTheContent();

        // The title and the text are the published ones again.
        $discarded = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $discarded);
        self::assertSame('Home', $discarded->getProperty('title'));
        $discardedText = $discarded->getNode('main')->getNode('text');
        self::assertInstanceOf(NodeInterface::class, $discardedText);
        self::assertSame('The text of the home page.', $discardedText->getProperty('text'));
    }

    #[Test]
    public function theSelectedChangesArePublished(): void
    {
        $this->openReview();
        $home = $this->changeTheTitleOfTheHomePage('A new title');
        $this->changeTheTitleOfTheAboutUsPage('Another new title');

        $response = $this->post('publishSelected', ['nodes' => [$home->getContextPath()]]);

        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        $this->refreshTheContent();

        // Only the selected change is published - the other one is still a change.
        $published = $this->nodeInLiveWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $published);
        self::assertSame('A new title', $published->getProperty('title'));
        $notPublished = $this->nodeInLiveWorkspace($this->sitePath('/about-us'));
        self::assertInstanceOf(NodeInterface::class, $notPublished);
        self::assertSame('About us', $notPublished->getProperty('title'));

        $documentsWithChanges = $this->documentsWithChanges();
        self::assertCount(1, $documentsWithChanges);
        self::assertSame('Another new title', $documentsWithChanges[0]->label);
    }

    #[Test]
    public function theSelectedChangesAreDiscarded(): void
    {
        $this->openReview();
        $home = $this->changeTheTitleOfTheHomePage('A new title');
        $this->changeTheTitleOfTheAboutUsPage('Another new title');

        $response = $this->post('discardSelected', ['nodes' => [$home->getContextPath()]]);

        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        $this->refreshTheContent();

        // Only the selected change is discarded - the other one is still a change.
        $discarded = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $discarded);
        self::assertSame('Home', $discarded->getProperty('title'));
        $notDiscarded = $this->nodeInTestWorkspace($this->sitePath('/about-us'));
        self::assertInstanceOf(NodeInterface::class, $notDiscarded);
        self::assertSame('Another new title', $notDiscarded->getProperty('title'));
    }

    #[Test]
    public function theSelectedDocumentsArePublished(): void
    {
        $this->openReview();
        $this->changeTheTitleOfTheHomePage('A new title');
        $aboutUs = $this->changeTheTitleOfTheAboutUsPage('Another new title');

        $response = $this->post('publishSelected', ['documents' => [$aboutUs->getContextPath()]]);

        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        $this->refreshTheContent();

        // The document of the selection is published with all of its changes, the other
        // document is not touched.
        $published = $this->nodeInLiveWorkspace($this->sitePath('/about-us'));
        self::assertInstanceOf(NodeInterface::class, $published);
        self::assertSame('Another new title', $published->getProperty('title'));
        $notPublished = $this->nodeInLiveWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $notPublished);
        self::assertSame('Home', $notPublished->getProperty('title'));
    }

    #[Test]
    public function allTheChangesOfTheWorkspaceArePublished(): void
    {
        $this->openReview();
        $this->changeTheTitleOfTheHomePage('A new title');
        $this->changeTheTitleOfTheAboutUsPage('Another new title');

        $response = $this->post('publishAll');

        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        $this->refreshTheContent();

        $published = $this->nodeInLiveWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $published);
        self::assertSame('A new title', $published->getProperty('title'));
        $publishedAboutUs = $this->nodeInLiveWorkspace($this->sitePath('/about-us'));
        self::assertInstanceOf(NodeInterface::class, $publishedAboutUs);
        self::assertSame('Another new title', $publishedAboutUs->getProperty('title'));

        self::assertSame([], $this->documentsWithChanges());
    }

    #[Test]
    public function allTheChangesOfTheWorkspaceAreDiscarded(): void
    {
        $this->openReview();
        $this->changeTheTitleOfTheHomePage('A new title');
        $this->changeTheTitleOfTheAboutUsPage('Another new title');

        $response = $this->post('discardAll');

        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        $this->refreshTheContent();

        $discarded = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $discarded);
        self::assertSame('Home', $discarded->getProperty('title'));
        $discardedAboutUs = $this->nodeInTestWorkspace($this->sitePath('/about-us'));
        self::assertInstanceOf(NodeInterface::class, $discardedAboutUs);
        self::assertSame('About us', $discardedAboutUs->getProperty('title'));

        self::assertSame([], $this->documentsWithChanges());
    }

    #[Test]
    public function aRemovedDocumentIsPublished(): void
    {
        $this->openReview();
        $aboutUs = $this->removeTheAboutUsPage();

        $response = $this->post('publishDocument', ['document' => $aboutUs->getContextPath()]);

        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        $this->refreshTheContent();

        // The document is not on the website any more.
        self::assertNull($this->nodeInLiveWorkspace($this->sitePath('/about-us')));
    }

    #[Test]
    public function aRemovedDocumentIsDiscarded(): void
    {
        $this->openReview();
        $aboutUs = $this->removeTheAboutUsPage();

        $response = $this->post('discardChange', ['node' => $aboutUs->getContextPath()]);

        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        $this->refreshTheContent();

        // The document is back - the change that removed it is gone.
        $restored = $this->nodeInTestWorkspace($this->sitePath('/about-us'));
        self::assertInstanceOf(NodeInterface::class, $restored);
        self::assertSame('About us', $restored->getProperty('title'));
    }

    #[Test]
    public function aDocumentThatWasCreatedInTheWorkspaceIsDiscardedWithItsContent(): void
    {
        $this->openReview();
        $newDocument = $this->createANewPage();

        $response = $this->post('discardDocument', ['document' => $newDocument->getContextPath()]);

        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));
        $this->refreshTheContent();

        // Neither the document nor its content is left behind - a child whose parent is
        // gone is an orphan that the content repository cannot do anything with.
        self::assertNull($this->nodeInTestWorkspace($this->sitePath('/new-page')));
        self::assertNull($this->nodeInTestWorkspace($this->sitePath('/new-page/main')));
        self::assertNull($this->nodeInTestWorkspace($this->sitePath('/new-page/main/text')));
    }

    #[Test]
    public function aUserWithoutThePrivilegeToPublishCannotPublish(): void
    {
        // An editor without the privilege to publish to the live workspace.
        $this->authenticateAs(['Neos.Neos:RestrictedEditor']);
        $this->openReview();
        $home = $this->changeTheTitleOfTheHomePage('A new title');

        $response = $this->post('publishChange', ['node' => $home->getContextPath()]);

        self::assertSame(403, $response->getStatusCode(), $this->answerOf($response));
        $this->refreshTheContent();

        // Nothing was published - the change is still a change.
        $published = $this->nodeInLiveWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $published);
        self::assertSame('Home', $published->getProperty('title'));
        self::assertCount(1, $this->documentsWithChanges());
    }

    /**
     * The title of a button, as it stands in the markup of the review.
     *
     * @param array<int, string> $parameters
     */
    private function titleOfTheButton(string $translationId, array $parameters = []): string
    {
        $translator = $this->getObject(Translator::class);
        $title = (string)$translator->translateById(
            $translationId,
            $parameters,
            null,
            null,
            'Main',
            'Shel.Neos.WorkspaceModule'
        );

        return htmlspecialchars($title, ENT_QUOTES);
    }

    /**
     * The home page with a new title.
     */
    private function changeTheTitleOfTheHomePage(string $title): NodeInterface
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $home->setProperty('title', $title);
        $this->persistenceManager->persistAll();

        return $home;
    }

    /**
     * A file of the media collection, as the change of an asset property holds it.
     */
    private function createAsset(): Asset
    {
        $resource = $this->resourceManager->importResource(__DIR__ . '/../Fixtures/Resources/example.txt');
        $asset = new Asset($resource);
        $asset->setTitle('A file');
        $this->assetRepository->add($asset);
        $this->persistenceManager->persistAll();

        return $asset;
    }

    /**
     * The about us page with a new title.
     */
    private function changeTheTitleOfTheAboutUsPage(string $title): NodeInterface
    {
        $aboutUs = $this->nodeInTestWorkspace($this->sitePath('/about-us'));
        self::assertInstanceOf(NodeInterface::class, $aboutUs);
        $aboutUs->setProperty('title', $title);
        $this->persistenceManager->persistAll();

        return $aboutUs;
    }

    /**
     * The text of the home page with a new text.
     */
    private function changeTheTextOfTheHomePage(string $text): NodeInterface
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $textNode = $home->getNode('main')->getNode('text');
        self::assertInstanceOf(NodeInterface::class, $textNode);
        $textNode->setProperty('text', $text);
        $this->persistenceManager->persistAll();

        return $textNode;
    }

    /**
     * The about us page, removed in the workspace.
     */
    private function removeTheAboutUsPage(): NodeInterface
    {
        $aboutUs = $this->nodeInTestWorkspace($this->sitePath('/about-us'));
        self::assertInstanceOf(NodeInterface::class, $aboutUs);
        $aboutUs->remove();
        $this->persistenceManager->persistAll();

        return $aboutUs;
    }

    /**
     * A new page with a text, created in the workspace.
     */
    private function createANewPage(): NodeInterface
    {
        $site = $this->nodeInTestWorkspace('/sites/' . $this->siteNodeName);
        self::assertInstanceOf(NodeInterface::class, $site);
        $newDocument = $site->createNode('new-page', $this->nodeTypeManager->getNodeType('Acme.Demo:Page'));
        $newDocument->setProperty('title', 'New page');
        $this->createTextIn($newDocument, 'The text of the new page.');
        $this->persistenceManager->persistAll();

        return $newDocument;
    }

    /**
     * The path of the home page, as the review and the actions use it.
     */
    private function contextPathOfTheHomePage(): string
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);

        return $home->getContextPath();
    }

    /**
     * A user with the given roles.
     *
     * The account is saved, so that the session of the request can load it again.
     *
     * @param list<string> $roleNames
     */
    private function authenticateAs(array $roleNames): void
    {
        $account = new Account();
        $account->setAccountIdentifier('reviewer-' . ++$this->accounts);
        $account->setAuthenticationProviderName('TestingProvider');
        $account->setRoles(array_map(
            fn (string $roleName) => $this->policyService->getRole($roleName),
            $roleNames
        ));
        $this->getObject(AccountRepository::class)->add($account);
        $this->persistenceManager->persistAll();
        $this->authenticateAccount($account);
    }

    /**
     * The review of the workspace, as the reviewer opens it.
     *
     * The answer carries the token that every request of the browser needs and the cookie
     * of the session - the browser keeps both.
     */
    private function openReview(): void
    {
        $response = $this->request('show');
        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));

        $body = (string)$response->getBody();
        self::assertSame(
            1,
            preg_match('/X-Flow-Csrftoken&quot;:&quot;([a-f0-9]+)&quot;/', $body, $matches),
            'the review carries the token for the requests of the browser'
        );
        $this->csrfToken = $matches[1] ?? '';

        $setCookie = $response->getHeaderLine('Set-Cookie');
        self::assertSame(1, preg_match('/^[^=]+=([^;]+)/', $setCookie, $cookie), 'the review starts a session');
        $this->session = $cookie[1] ?? '';
    }

    /**
     * The documents of the review, with the paths the review uses for them.
     *
     * @return list<string> the paths of the documents, in the order of the list
     */
    private function documentsOfTheReview(): array
    {
        $response = $this->request('documentTree');
        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));

        preg_match_all('/data-document="([^"]*)"/', (string)$response->getBody(), $matches);

        return $matches[1];
    }

    /**
     * The changes of a document, with the paths the review uses for them.
     *
     * @return list<string> the paths of the changes, in the order of the list
     */
    private function changesOfTheDocument(string $document): array
    {
        $response = $this->request('documentChanges', ['document' => $document]);
        self::assertSame(200, $response->getStatusCode(), $this->answerOf($response));

        preg_match_all('/data-nodepath="([^"]*)"/', (string)$response->getBody(), $matches);

        return $matches[1];
    }

    /**
     * The node the link to the content module points to.
     *
     * @param string $body the answer of the review
     */
    private function nodeArgumentOfTheContentModuleLink(string $body): string
    {
        if (preg_match('/neos\/content\?node=([^"]*)"/', $body, $matches) !== 1) {
            self::fail('the answer holds no link to the content module');
        }

        return $matches[1];
    }

    /**
     * A request of the browser, with the session and the token of the review.
     *
     * @param array<string, mixed> $arguments
     */
    private function post(string $action, array $arguments = []): ResponseInterface
    {
        return $this->request($action, $arguments, 'POST');
    }

    /**
     * A request of the browser.
     *
     * @param array<string, mixed> $arguments
     */
    private function request(string $action, array $arguments = [], string $method = 'GET'): ResponseInterface
    {
        $moduleArguments = array_merge([
            '@package' => 'Shel.Neos.WorkspaceModule',
            '@controller' => 'Workspaces',
            '@action' => $action,
            '@format' => 'htmx',
            'workspace' => 'test',
        ], $arguments);

        $uri = new Uri('http://localhost/neos/management/workspaces?' . http_build_query([
            'moduleArguments' => $moduleArguments,
        ]));

        $request = $this->getObject(ServerRequestFactoryInterface::class)->createServerRequest($method, $uri);
        if ($method === 'POST') {
            // The arguments of the request travel in the body of the request.
            $request = $request->withParsedBody(['moduleArguments' => $moduleArguments]);
        }
        if ($this->session !== null) {
            $request = $request->withCookieParams(['Flow_Testing_Session' => $this->session]);
        }
        if ($this->csrfToken !== null) {
            $request = $request->withHeader('X-Flow-Csrftoken', $this->csrfToken);
        }

        return $this->browser->sendRequest($request);
    }

    /**
     * A request out on the route of the module, not to the backend module, with its
     * arguments.
     */
    private function directRequest(string $path): ResponseInterface
    {
        $request = $this->getObject(ServerRequestFactoryInterface::class)
            ->createServerRequest('GET', new Uri('http://localhost' . $path));
        if ($this->session !== null) {
            $request = $request->withCookieParams(['Flow_Testing_Session' => $this->session]);
        }

        return $this->browser->sendRequest($request);
    }

    /**
     * The documents of the workspace that have changes.
     *
     * @return list<\Shel\Neos\WorkspaceModule\ViewModel\DocumentItem>
     */
    private function documentsWithChanges(): array
    {
        $this->workspaceChangesService->clearCache();

        $documents = [];
        foreach ($this->workspaceChangesService->getDocumentsWithChanges($this->testWorkspace()) as $site) {
            foreach ($site['documents'] as $document) {
                $documents[] = $document;
            }
        }

        return $documents;
    }

    /**
     * The answer of the module, as text - it is the reason of a failed request.
     */
    private function answerOf(ResponseInterface $response): string
    {
        $body = strip_tags((string)$response->getBody());

        return 'The module answered: ' . trim(preg_replace('/\s+/', ' ', $body) ?? '');
    }

    /**
     * The content repository has to forget the nodes it holds, so that the nodes are read
     * again from the database.
     */
    private function refreshTheContent(): void
    {
        $this->nodeDataRepository->flushNodeRegistry();
        $this->contextFactory->reset();
    }
}
