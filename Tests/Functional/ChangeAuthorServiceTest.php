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

use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\Flow\Configuration\ConfigurationManager;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\AccountRepository;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Repository\UserRepository;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\EventLog\Domain\Model\NodeEvent;
use Neos\Party\Domain\Model\PersonName;
use PHPUnit\Framework\Attributes\Test;
use Shel\Neos\WorkspaceModule\Domain\Repository\NodeEventRepository;
use Shel\Neos\WorkspaceModule\Service\ChangeAuthorService;

/**
 * The tests of the author of a change: the one who changed a node last.
 */
class ChangeAuthorServiceTest extends WorkspaceTestCase
{
    private NodeEventRepository $nodeEventRepository;
    private EntityManagerInterface $entityManager;
    private UserRepository $userRepository;
    private AccountRepository $accountRepository;
    private UserService $userService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->nodeEventRepository = $this->getObject(NodeEventRepository::class);
        $this->entityManager = $this->getObject(EntityManagerInterface::class);
        $this->userRepository = $this->getObject(UserRepository::class);
        $this->accountRepository = $this->getObject(AccountRepository::class);
        $this->userService = $this->getObject(UserService::class);
    }

    #[Test]
    public function aChangeWithAnEventHasTheAuthorOfTheEventAsItsAuthor(): void
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $this->createUser('max', 'Max Mustermann');
        $this->createEvent($home, 'Node.Updated', 'max');

        $authors = $this->changeAuthorService(true)->authorsOf([$home]);

        self::assertSame([$home->getIdentifier() => 'Max Mustermann'], $authors);
    }

    #[Test]
    public function aChangeWithoutAnEventHasNoAuthor(): void
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $this->createUser('max', 'Max Mustermann');

        $authors = $this->changeAuthorService(true)->authorsOf([$home]);

        self::assertSame([], $authors);
    }

    #[Test]
    public function anEventWithoutAnAccountHasNoAuthor(): void
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $this->createEvent($home, 'Node.Updated', null);

        $authors = $this->changeAuthorService(true)->authorsOf([$home]);

        self::assertSame([], $authors);
    }

    #[Test]
    public function aPublishIsNotTheChangeOfTheContent(): void
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $this->createUser('max', 'Max Mustermann');
        $this->createUser('reviewer', 'Rita Reviewer');
        $this->createEvent($home, 'Node.Updated', 'max');
        $this->createEvent($home, 'Node.Published', 'reviewer');

        $authors = $this->changeAuthorService(true)->authorsOf([$home]);

        self::assertSame([$home->getIdentifier() => 'Max Mustermann'], $authors);
    }

    #[Test]
    public function withoutTheLogOfEventsThereIsNoAuthor(): void
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $this->createUser('max', 'Max Mustermann');
        $this->createEvent($home, 'Node.Updated', 'max');

        $authors = $this->changeAuthorService(false)->authorsOf([$home]);

        self::assertSame([], $authors);
    }

    #[Test]
    public function theNewestEventOfANodeDecidesWhoChangedIt(): void
    {
        $home = $this->nodeInTestWorkspace($this->sitePath('/home'));
        self::assertInstanceOf(NodeInterface::class, $home);
        $this->createUser('max', 'Max Mustermann');
        // The editor changed the node, a script changed it afterwards - the script is the
        // one who changed it last, and it has no account.
        $this->createEvent($home, 'Node.Updated', 'max');
        $this->createEvent($home, 'Node.Updated', null);

        $authors = $this->changeAuthorService(true)->authorsOf([$home]);

        self::assertSame([], $authors);
    }

    /**
     * The service with the log of events switched on or off.
     */
    private function changeAuthorService(bool $eventLogEnabled): ChangeAuthorService
    {
        $configurationManager = $this->createMock(ConfigurationManager::class);
        $configurationManager
            ->method('getConfiguration')
            ->with('Settings', 'Neos.Neos.eventLog.enabled')
            ->willReturn($eventLogEnabled);

        return new ChangeAuthorService(
            $this->entityManager,
            $this->userService,
            $configurationManager
        );
    }

    /**
     * A user of the backend, with the account of the given name.
     */
    private function createUser(string $accountIdentifier, string $label): void
    {
        $account = new Account();
        $account->setAccountIdentifier($accountIdentifier);
        $account->setAuthenticationProviderName('Neos.Neos:Backend');
        $this->accountRepository->add($account);
        $name = new PersonName();
        $name->setFirstName($label);
        $user = new User();
        $user->setName($name);
        $user->addAccount($account);
        $this->userRepository->add($user);
        $this->persistenceManager->persistAll();
    }

    /**
     * An event of the content repository, as the log of the events of Neos writes it.
     */
    private function createEvent(NodeInterface $node, string $eventType, ?string $accountIdentifier): void
    {
        $event = new NodeEvent($eventType, [], $accountIdentifier);
        $event->setNode($node);
        $this->nodeEventRepository->add($event);
        $this->persistenceManager->persistAll();
    }
}
