describe('Review', () => {
    /**
     * The labels of the changes of the document that is open, in the order they are shown.
     */
    const changeLabels = () =>
        Cypress.$('.workspace-review-change-list > .neos-content-change')
            .map((_, change) => Cypress.$(change).find('.neos-content-change-label').text())
            .toArray();

    /**
     * The labels of the documents of the list, in the order they are shown.
     */
    const documentLabels = () =>
        Cypress.$('.workspace-review-document-row')
            .map((_, row) => Cypress.$(row).find('.workspace-review-document-label').text())
            .toArray();

    /**
     * Chooses the order of the review.
     *
     * @param {string} mode the order that is chosen
     */
    const chooseOrder = (mode) => {
        cy.get(`[data-role="sort-switcher"] [data-sort-mode="${mode}"]`).click();
    };

    beforeEach(() => {
        cy.visit('/review.html', {
            onBeforeLoad: (window) => {
                window.localStorage.clear();
            },
        });
    });

    it('Should show the changes in the order of the tree', () => {
        cy.get('.workspace-review-change-list').then(() => {
            expect(changeLabels()).to.deep.equal(['First', 'Second', 'Third']);
            expect(documentLabels()).to.deep.equal(['Startseite', 'Über uns', 'Kontakt']);
        });
    });

    it('Should sort the changes by the date of the change, the newest first', () => {
        chooseOrder('date');

        cy.get('.workspace-review-change-list').then(() => {
            expect(changeLabels()).to.deep.equal(['Second', 'Third', 'First']);
        });
    });

    it('Should keep the documents with their children and sort them by the date', () => {
        chooseOrder('date');

        cy.get('.workspace-review-document-list').then(() => {
            // The document with the newest change comes first - the document below it comes with it.
            expect(documentLabels()).to.deep.equal(['Kontakt', 'Startseite', 'Über uns']);
        });
    });

    it('Should keep the breadcrumb above the document it belongs to', () => {
        chooseOrder('date');

        cy.get('.workspace-review-document-breadcrumb').then(($breadcrumb) => {
            // The breadcrumb names the way to the document below it.
            expect($breadcrumb.text()).to.contain('Leistungen');
            expect(
                $breadcrumb
                    .next('.workspace-review-document-row')
                    .find('.workspace-review-document-label')
                    .text(),
            ).to.equal('Über uns');
        });
    });

    it('Should keep the order of the date when the page is loaded again', () => {
        chooseOrder('date');
        cy.reload();

        cy.get('.workspace-review-change-list').then(() => {
            expect(changeLabels()).to.deep.equal(['Second', 'Third', 'First']);
        });
    });

    it('Should go back to the order of the tree', () => {
        chooseOrder('date');
        chooseOrder('position');

        cy.get('.workspace-review-change-list').then(() => {
            expect(changeLabels()).to.deep.equal(['First', 'Second', 'Third']);
        });
    });

    it('Should show the order that is chosen', () => {
        chooseOrder('date');

        cy.get('[data-role="sort-switcher"]').should('have.attr', 'data-sort-mode', 'date');
        cy.get('[data-role="sort-switcher"] .workspace-review-sort-value').should('have.text', 'Datum');
    });
});
