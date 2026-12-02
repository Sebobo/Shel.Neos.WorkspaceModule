<?php

declare(strict_types=1);

namespace Shel\Neos\WorkspaceModule\Tests\Functional;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\AccountRepository;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\EventLog\Domain\Model\NodeEvent;
use Neos\Party\Domain\Model\PersonName;
use PHPUnit\Framework\Attributes\Test;
use Shel\Neos\WorkspaceModule\Service\WorkspaceActivityService;

/**
 * The tests of the last change of a workspace.
 *
 * The author of the change is taken from the log of the events of the content repository.
 */
class WorkspaceActivityServiceTest extends WorkspaceTestCase
{
    protected $testableSecurityEnabled = true;

    private WorkspaceActivityService $workspaceActivityService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspaceActivityService = $this->getObject(WorkspaceActivityService::class);
    }

    #[Test]
    public function aWorkspaceWithoutChangesHasNoLastChange(): void
    {
        self::assertNull($this->workspaceActivityService->lastChangeOf($this->testWorkspace()));
    }

    #[Test]
    public function theAuthorOfTheLastChangeIsFound(): void
    {
        $this->authenticateAs('reviewer');
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $home->setProperty('title', 'A new title');
        $this->persistenceManager->persistAll();
        $this->addTheEventOfTheChange('reviewer');

        $activity = $this->workspaceActivityService->lastChangeOf($this->testWorkspace());

        self::assertNotNull($activity);
        self::assertSame('Test Reviewer', $activity->author);
    }

    #[Test]
    public function aChangeWithoutAnAuthorHasNoAuthor(): void
    {
        $this->authenticateAs('reviewer');
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $home->setProperty('title', 'A new title');
        $this->persistenceManager->persistAll();
        $this->addTheEventOfTheChange(null);

        $activity = $this->workspaceActivityService->lastChangeOf($this->testWorkspace());

        self::assertNotNull($activity);
        self::assertNull($activity->author);
    }

    /**
     * The event of a change of the content, as the log of the events of the content
     * repository holds it.
     */
    private function addTheEventOfTheChange(?string $accountIdentifier): void
    {
        $event = new NodeEvent('Node.Updated', [], $accountIdentifier);
        $event->setWorkspaceName('test');
        $this->persistenceManager->add($event);
        $this->persistenceManager->persistAll();
    }

    /**
     * A user with an account of the backend, as the editor of the content is.
     */
    private function authenticateAs(string $username): void
    {
        $user = new User();
        $user->setName(new PersonName('', 'Test', '', 'Reviewer', '', $username));
        $this->getObject(UserService::class)->addUser($username, 'password', $user, ['Neos.Neos:Editor']);
        $this->persistenceManager->persistAll();

        $account = $this->getObject(AccountRepository::class)
            ->findByAccountIdentifierAndAuthenticationProviderName($username, 'Neos.Neos:Backend');
        self::assertInstanceOf(Account::class, $account);
        $this->authenticateAccount($account);
    }
}
