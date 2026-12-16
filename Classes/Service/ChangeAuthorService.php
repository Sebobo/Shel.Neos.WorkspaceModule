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

use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Configuration\ConfigurationManager;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\EventLog\Domain\Model\NodeEvent;
use Neos\Neos\EventLog\Integrations\ContentRepositoryIntegrationService;

/**
 * The one who changed a node last.
 *
 * The information comes from the log of content events of Neos, which is optional: an
 * installation that does not switch it on has no events, and the changes of such an
 * installation have no author.
 */
#[Flow\Scope('singleton')]
final class ChangeAuthorService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserService $userService,
        private readonly ConfigurationManager $configurationManager,
    ) {
    }

    /**
     * The authors of the changes: the one who touched a node last.
     *
     * A node can be changed in a workspace of its own and be published into the workspace
     * that is reviewed - so the events are not looked for in the workspace of the change
     * alone, but for the node itself. The newest event of a node is the one that counts:
     * a publish is not a change of the content, it is the reviewer handing it over.
     *
     * A change that was made without an account - by a script or by the agent - has no
     * author: the one who touched the node before it is not the one who changed it last.
     *
     * @param list<NodeInterface> $changes the changes of a document
     * @return array<string, string> the identifier of the node => the label of the author
     */
    public function authorsOf(array $changes): array
    {
        if (!$this->isEventLogEnabled()) {
            return [];
        }

        $identifiers = [];
        foreach ($changes as $change) {
            $identifiers[] = $change->getIdentifier();
        }
        if ($identifiers === []) {
            return [];
        }

        // Only the newest event of every node is asked for: the older events of a node say
        // nothing about who changed it last. The database answers with one row per change,
        // so that the events of a node that was changed many times are not read at all.
        $events = $this->entityManager->createQuery(sprintf(
            'SELECT e.nodeIdentifier AS nodeIdentifier, e.accountIdentifier AS accountIdentifier FROM %s e WHERE e.uid IN (SELECT MAX(newest.uid) FROM %s newest WHERE newest.nodeIdentifier IN (:identifiers) AND newest.eventType <> :published GROUP BY newest.nodeIdentifier)',
            NodeEvent::class,
            NodeEvent::class
        ))
            ->setParameter('identifiers', $identifiers)
            ->setParameter('published', ContentRepositoryIntegrationService::DOCUMENT_PUBLISHED)
            ->getArrayResult();

        $authors = [];
        foreach ($events as $event) {
            $accountIdentifier = $event['accountIdentifier'];
            if ($accountIdentifier === null) {
                continue;
            }
            $user = $this->userService->getUser($accountIdentifier);
            if ($user === null) {
                continue;
            }
            $authors[$event['nodeIdentifier']] = $user->getLabel();
        }

        return $authors;
    }

    /**
     * Whether the log of content events is switched on.
     *
     * The log is optional - an installation without it has no events, and asking for them
     * would be a waste of time.
     */
    private function isEventLogEnabled(): bool
    {
        return $this->configurationManager
            ->getConfiguration('Settings', 'Neos.Neos.eventLog.enabled') === true;
    }
}
