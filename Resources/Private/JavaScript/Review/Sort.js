/**
 * The order of the documents of the review and of their changes.
 *
 * The order is a setting of the browser and not of the review: it is kept in the local
 * storage, so that it is the same the next time the review is opened - and it is the same
 * for every workspace that is reviewed.
 *
 * The documents are ordered by the position they have in the content tree or by the date of
 * their newest change, the changes of a document by the position they have in the document
 * or by the date of the change. The newest change comes first.
 *
 * The order of the server is the order of the content tree. It is marked on the elements
 * the first time they are seen, so that the order by date can be left again.
 */
const SORT_STORAGE_KEY = 'shel.neos.workspacemodule.sort';
const SORT_POSITION = 'position';
const SORT_DATE = 'date';

/**
 * The order that is chosen.
 *
 * @returns {string}
 */
const currentSortMode = () => {
    try {
        const stored = window.localStorage.getItem(SORT_STORAGE_KEY);
        return stored === SORT_DATE ? SORT_DATE : SORT_POSITION;
    } catch (error) {
        // The storage of the browser can be switched off - the order of the tree is used then.
        return SORT_POSITION;
    }
};

/**
 * Keeps the order that is chosen in the storage of the browser.
 *
 * @param {string} mode
 */
const storeSortMode = (mode) => {
    try {
        window.localStorage.setItem(SORT_STORAGE_KEY, mode);
    } catch (error) {
        // The storage of the browser can be switched off - the order is kept for this request alone.
    }
};

/**
 * The position an element has in the order of the server.
 *
 * The elements that are seen for the first time get the position they have in the order
 * they are rendered in - that is the order of the server.
 *
 * @param {HTMLElement[]} elements
 */
const markPositions = (elements) => {
    let next = 0;
    elements.forEach((element) => {
        const position = element.getAttribute('data-position');
        if (position === null) {
            return;
        }
        next = Math.max(next, parseInt(position, 10) + 1);
    });
    elements.forEach((element) => {
        if (element.hasAttribute('data-position')) {
            return;
        }
        element.setAttribute('data-position', String(next));
        next += 1;
    });
};

/**
 * The position an element has in the order of the server.
 *
 * @param {HTMLElement} element
 * @returns {number}
 */
const positionOf = (element) => parseInt(element.getAttribute('data-position') || '0', 10);

/**
 * The time of the change an element stands for.
 *
 * @param {HTMLElement} element
 * @returns {number}
 */
const timestampOf = (element) => parseInt(element.getAttribute('data-timestamp') || '0', 10) || 0;

/**
 * The changes of the document that is open, in the order they are chosen.
 *
 * @param {string} mode
 */
const sortChanges = (mode) => {
    const list = document.querySelector('.workspace-review-change-list');
    if (!list) {
        return;
    }
    const changes = Array.from(list.querySelectorAll(':scope > .neos-content-change'));
    if (changes.length === 0) {
        return;
    }
    markPositions(changes);

    if (mode === SORT_DATE) {
        // the newest change comes first
        changes.sort((left, right) => timestampOf(right) - timestampOf(left));
    } else {
        changes.sort((left, right) => positionOf(left) - positionOf(right));
    }

    changes.forEach((change) => list.appendChild(change));
};

/**
 * The documents of a site, grouped by the document they sit below.
 *
 * The list of the documents is a flat list of rows that are indented by the level of their
 * document - the documents below a document follow it directly. A group is a document with
 * the documents below it, so that the list can be sorted without breaking the tree apart.
 *
 * The breadcrumb above a row belongs to that row: it names the way to the document, and it
 * has to stay with it when the list is sorted.
 *
 * @param {HTMLElement} site
 * @returns {{root: HTMLElement, entries: {row: HTMLElement, breadcrumb: HTMLElement|null}[]}[]}
 */
const groupDocumentRows = (site) => {
    const rows = Array.from(site.querySelectorAll(':scope > .workspace-review-document-row'));
    const rowsByContextPath = {};
    rows.forEach((row) => {
        rowsByContextPath[row.getAttribute('data-document') || ''] = row;
    });

    /**
     * The document of a group: the one at the top of it.
     *
     * @param {HTMLElement} row
     * @returns {HTMLElement}
     */
    const rootOf = (row) => {
        const visited = {};
        let current = row;
        let parent = current.getAttribute('data-parent') || '';
        while (parent !== '' && !visited[parent] && rowsByContextPath[parent]) {
            visited[parent] = true;
            current = rowsByContextPath[parent];
            parent = current.getAttribute('data-parent') || '';
        }
        return current;
    };

    const groups = [];
    let currentGroup = null;
    let breadcrumb = null;
    Array.from(site.children).forEach((child) => {
        if (child.classList.contains('workspace-review-document-breadcrumb')) {
            breadcrumb = child;
            return;
        }
        if (!child.classList.contains('workspace-review-document-row')) {
            return;
        }
        const root = rootOf(child);
        if (!currentGroup || currentGroup.root !== root) {
            currentGroup = { root, entries: [] };
            groups.push(currentGroup);
        }
        currentGroup.entries.push({ row: child, breadcrumb });
        breadcrumb = null;
    });

    return groups;
};

/**
 * The time of the newest change of a group of documents.
 *
 * @param {{entries: {row: HTMLElement}[]}} group
 * @returns {number}
 */
const groupTimestamp = (group) => group.entries.reduce((newest, entry) => Math.max(newest, timestampOf(entry.row)), 0);

/**
 * The documents of the review, in the order they are chosen.
 *
 * @param {string} mode
 */
const sortDocuments = (mode) => {
    document.querySelectorAll('.workspace-review-site').forEach((site) => {
        const groups = groupDocumentRows(site);
        if (groups.length === 0) {
            return;
        }
        markPositions(groups.flatMap((group) => group.entries.map((entry) => entry.row)));

        if (mode === SORT_DATE) {
            // the group with the newest change comes first
            groups.sort((left, right) => groupTimestamp(right) - groupTimestamp(left));
        } else {
            groups.sort((left, right) => positionOf(left.entries[0].row) - positionOf(right.entries[0].row));
        }

        groups.forEach((group) => {
            group.entries.forEach((entry) => {
                if (entry.breadcrumb) {
                    site.appendChild(entry.breadcrumb);
                }
                site.appendChild(entry.row);
            });
        });
    });
};

/**
 * Shows the order that is chosen in the switchers.
 *
 * @param {string} mode
 */
const updateSwitchers = (mode) => {
    document.querySelectorAll('[data-role="sort-switcher"]').forEach((switcher) => {
        switcher.setAttribute('data-sort-mode', mode);

        const chosen = switcher.querySelector(`[data-sort-mode="${mode}"]`);
        const value = switcher.querySelector('.workspace-review-sort-value');
        if (chosen && value) {
            value.textContent = chosen.getAttribute('data-sort-label') || '';
        }

        switcher.querySelectorAll('.workspace-review-sort-option').forEach((option) => {
            const check = option.querySelector('i');
            if (!check) {
                return;
            }
            if (option.getAttribute('data-sort-mode') === mode) {
                check.classList.remove('invisible');
            } else {
                check.classList.add('invisible');
            }
        });
    });
};

/**
 * Brings the order of the documents and of their changes into the page.
 */
export const applySort = () => {
    const mode = currentSortMode();
    updateSwitchers(mode);
    sortChanges(mode);
    sortDocuments(mode);
};

/**
 * The switchers of the order: they change the order of the whole review.
 */
export const setupSortSwitchers = () => {
    document.body.addEventListener('click', (event) => {
        const target = event.target;
        if (!(target instanceof Element)) {
            return;
        }
        const option = target.closest('.workspace-review-sort-option');
        if (!option) {
            return;
        }
        // the fragment of the url names the document that is open - it must not change
        event.preventDefault();

        const mode = option.getAttribute('data-sort-mode') === SORT_DATE ? SORT_DATE : SORT_POSITION;
        storeSortMode(mode);
        updateSwitchers(mode);
        sortChanges(mode);
        sortDocuments(mode);
    });
};
