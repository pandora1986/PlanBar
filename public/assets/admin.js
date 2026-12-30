// Admin-Bereich: Zeilen hinzufügen, Felder per Ziehen sortieren, Optionsfeld je nach Typ ein-/ausblenden, Rückfragen vor dem Löschen.
(function () {
  'use strict';
  var counter = 1000;

  function toggleOptions(card) {
    var type = card.querySelector('[data-typ]');
    var options = card.querySelector('[data-optionen]');
    if (!type || !options) return;
    options.hidden = ['select', 'options', 'multiple'].indexOf(type.value) === -1;
  }

  document.addEventListener('click', function (ev) {
    if (ev.target.closest('[data-drucken]')) {
      window.print();
      return;
    }
    var button = ev.target.closest('[data-hinzufuegen]');
    if (button) {
      var kind = button.getAttribute('data-hinzufuegen');
      var template = document.getElementById('vorlage-' + kind);
      var target = document.querySelector('[data-zeilen="' + kind + '"]');
      if (!template || !target) return;
      var html = template.innerHTML.replace(/__I__/g, String(counter++));
      target.insertAdjacentHTML('beforeend', html);
      if (target.hasAttribute('data-sortierbar')) prepareSorting(target, false);
      var added = target.lastElementChild;
      var first = added && added.querySelector('input:not([type=hidden]), select');
      if (first) first.focus();
      return;
    }
    var danger = ev.target.closest('[data-bestaetigen]');
    if (danger && !window.confirm(danger.getAttribute('data-bestaetigen'))) {
      ev.preventDefault();
    }
  });

  document.addEventListener('change', function (ev) {
    if (ev.target.matches('[data-typ]')) {
      toggleOptions(ev.target.closest('[data-feld]'));
    }
    // „Datum bis“ mit „Datum von“ vorbelegen
    if (ev.target.matches('input[name$="[date_from]"]')) {
      var to = ev.target.closest('tr').querySelector('input[name$="[date_to]"]');
      if (to && (!to.value || to.value < ev.target.value)) to.value = ev.target.value;
    }
  });

  // ------------------------------------------------ Felder per Ziehen sortieren
  // Pointer-Events statt HTML5-Drag&Drop, damit es auch auf Tablet und Handy geht. Nach jeder Verschiebung werden die
  // versteckten Positionsfelder 10, 20, 30 … neu nummeriert; gespeichert wird wie gehabt mit „Speichern“.
  var dragging = null;
  var pointerY = 0;
  var scrollFrame = 0;

  function prepareSorting(list, changed) {
    list.querySelectorAll('[data-ziehen]').forEach(function (handle) { handle.hidden = false; });
    var cards = Array.prototype.filter.call(list.children, function (c) { return c.matches('[data-feld]'); });
    cards.forEach(function (card, index) {
      var position = card.querySelector('[data-position]');
      if (position) position.value = (index + 1) * 10;
    });
    if (changed) {
      var hint = list.closest('section') && list.closest('section').querySelector('[data-sortier-hinweis]');
      if (hint) {
        hint.textContent = 'Reihenfolge geändert – bitte „Speichern“ klicken.';
        hint.classList.add('hinweis-achtung');
      }
    }
  }

  // Am Fensterrand weiterrollen, solange gezogen wird
  function edgeScroll() {
    if (!dragging) return;
    var edge = 70;
    if (pointerY < edge) window.scrollBy(0, -12);
    else if (pointerY > window.innerHeight - edge) window.scrollBy(0, 12);
    scrollFrame = requestAnimationFrame(edgeScroll);
  }

  document.addEventListener('pointerdown', function (ev) {
    var handle = ev.target.closest('[data-sortierbar] [data-ziehen]');
    if (!handle || ev.button !== 0) return;
    ev.preventDefault();
    dragging = handle.closest('[data-feld]');
    pointerY = ev.clientY;
    handle.setPointerCapture(ev.pointerId);
    dragging.classList.add('zieht');
    document.body.classList.add('sortiert-gerade');
    scrollFrame = requestAnimationFrame(edgeScroll);
  });

  document.addEventListener('pointermove', function (ev) {
    if (!dragging) return;
    pointerY = ev.clientY;
    var list = dragging.parentNode;
    var under = document.elementFromPoint(ev.clientX, ev.clientY);
    var target = under && under.closest('[data-feld]');
    if (!target || target === dragging || target.parentNode !== list) return;
    var cards = Array.prototype.slice.call(list.children);
    if (cards.indexOf(dragging) < cards.indexOf(target)) target.after(dragging);
    else target.before(dragging);
  });

  function drop() {
    if (!dragging) return;
    var list = dragging.parentNode;
    dragging.classList.remove('zieht');
    document.body.classList.remove('sortiert-gerade');
    cancelAnimationFrame(scrollFrame);
    dragging = null;
    prepareSorting(list, true);
  }
  document.addEventListener('pointerup', drop);
  document.addEventListener('pointercancel', drop);

  // Tastatur: Anfasser fokussieren, Pfeiltasten schieben das Feld
  document.addEventListener('keydown', function (ev) {
    var handle = ev.target.closest && ev.target.closest('[data-sortierbar] [data-ziehen]');
    if (!handle || (ev.key !== 'ArrowUp' && ev.key !== 'ArrowDown')) return;
    ev.preventDefault();
    var card = handle.closest('[data-feld]');
    var other = ev.key === 'ArrowUp' ? card.previousElementSibling : card.nextElementSibling;
    if (!other || !other.matches('[data-feld]')) return;
    if (ev.key === 'ArrowUp') other.before(card);
    else other.after(card);
    handle.focus();
    prepareSorting(card.parentNode, true);
  });

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-feld]').forEach(toggleOptions);
    document.querySelectorAll('[data-sortierbar]').forEach(function (list) { prepareSorting(list, false); });
  });
})();
