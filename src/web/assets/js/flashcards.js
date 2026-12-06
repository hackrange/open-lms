/*
 * My Flashcards: click a card to flip it and reveal the definition.
 *
 * The definition is already on the page, just hidden, so this works with
 * JavaScript off too.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    var cards = document.querySelectorAll('[data-flashcard]');
    if (!cards.length) { return; }

    Array.prototype.forEach.call(cards, function (card) {
        var button = card.querySelector('.flashcard-flip');
        var back   = card.querySelector('.flashcard-back');
        var hint   = card.querySelector('.flashcard-hint-text');
        if (!button || !back) { return; }

        button.addEventListener('click', function () {
            var showing = !back.hidden;
            back.hidden = showing;
            button.setAttribute('aria-expanded', showing ? 'false' : 'true');
            card.classList.toggle('is-flipped', !showing);
            if (hint) {
                hint.textContent = showing ? 'Show the definition' : 'Hide the definition';
            }
        });
    });
})();
