<?php

declare(strict_types=1);

namespace Shel\Neos\WorkspaceModule\Domain\Repository;

/**
 * This file is part of the Shel.Neos.WorkspaceModule package.
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\Repository;
use Neos\Neos\EventLog\Domain\Model\NodeEvent;

/**
 * The events of the content repository.
 *
 * The workspace is only known for the events of the nodes - the base class of the events
 * does not have it. So the queries about the workspace have to be made on the node events.
 */
#[Flow\Scope('singleton')]
class NodeEventRepository extends Repository
{
    public const ENTITY_CLASSNAME = NodeEvent::class;
}
