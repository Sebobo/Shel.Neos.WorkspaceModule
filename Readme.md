# An alternative workspace module with additional features for Neos CMS

This Neos CMS plugin provides an alternative workspace module with added features:

* New hierarchical workspace list
* New dialogs for creation, deletion and editing of workspaces
* Tracks and shows workspace creator, last editor and last publish date
* Can remove unpublished changes and rebase dependent workspaces on delete
* Share private workspaces with selected users

⚠️This plugin will be fully integrated into Neos 9.x and will be marked as deprecated afterward. ⚠️
Follow the integration on slack.neos.io in channel #project-new-workspace-module, or on [Github](https://github.com/neos/neos-development-collection/issues/4255). 

Support for the 8.3 + 8.4 version will be continued until the [EOL of 8.3 and 8.4 LTS](https://www.neos.io/features/release-process.html).

## Screenshots

### Module overview 

An overview with all available workspaces. 
Number of changes are shown as colored numbers instead a colored bar.

![Module overview](Documentation/Overview.png)

### Creation dialog

Create private or public workspaces. 
Set a base workspace where the changes from your created workspace will be published to.

![Creation dialog](Documentation/CreateDialog.png)

### Editing dialog

Edit workspaces you have managing rights for.

![Edit dialog](Documentation/EditDialog.png)

### Shared workspaces

Private workspaces can be shared with other users.

![Share workspace](Documentation/SharedWorkspace.png)

### Deletion dialog

Workspaces can be deleted at any time. 

**Notes:**

* unpublished changes in the workspace will be discarded
* dependent workspaces will be rebased on the base workspace

![Deletion dialog](Documentation/DeleteDialog.png)

## The review of a workspace

Beside the list of workspaces, the module offers a review of the unpublished changes of a
workspace: the documents with changes on the left, the changes of the selected document on the
right, with the diff of the changed properties. The list of the documents takes a third of the
review and can be made wider or narrower with the grip in its lower corner.
Discarding a change never leaves its children behind: a node that was created in the workspace
is removed together with the subtree below it, so that no child is left below a parent that
does not exist anymore.

The documents and their changes can be ordered by the position they have in the content tree
or by the date of their changes, the newest one first. The order is a setting of the browser:
it is kept in the local storage, so that it is the same the next time the review is opened.
The author of a change is shown next to its date - as far as the log of content events of Neos
knows it, which is an optional feature of Neos.

![Review changes](Documentation/ReviewChanges.png)

## The structure of the code

The code follows the style of the `Neos.Workspace.Ui` package of the core, so that the parts of
it that are worth it can be merged into the core later on.

## Installation

Run

```console
composer require shel/neos-workspace-module
```

Then apply database migrations

```console
./flow doctrine:migrate
```

### The assets of the user interface

The javascript and the stylesheets of the user interface are built - they are not part of the
repository. The released package contains them: the workflow "Create tag" builds them and
commits them to the release.

For a development installation, build them once

```console
yarn
yarn build
```

## Support

* Neos 8.3 + 8.4
* PostgreSQL & MySQL / MariaDB
                                
## Detailed feature list
                           
* New workspace list
  * Sort by title or last modification data
  * Group workspaces by their parent (base) workspaces
  * Tracks & displays user and date of last change in a workspace
  * Stores original creator of a workspace
  * Nagging screen to remind user of their own stale workspaces
* Optimised changes counts
  * Shows absolute number of changes instead of relation color bar
  * Async loading of changes counts in workspace overview
  * Shows disconnected nodes for workspace without valid changes
* New workspace deletion dialog
  * Allows preview of consequences and confirm
  * Force deletion of workspaces with unpublished changes and dependent workspaces
    * Will rebase dependent workspaces
* New workspace creation and editing dialog
  * New workspace will be created as public (internal) by default
  * Configurable workspace title validation
  * Select users to share a private workspace with
* The review of a workspace
  * Orders the documents and their changes by the position in the content tree or by the date
    of the changes, the newest one first
  * The order is kept in the local storage of the browser
  * Shows the author of a change next to its date, as far as the log of content events of
    Neos knows it

## License

See [License](LICENSE.txt)
