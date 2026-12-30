// Admin-Bereich: Zeilen hinzufügen, Felder per Ziehen sortieren, Optionsfeld je nach Typ ein-/ausblenden, Rückfragen vor dem Löschen.
(function () {
  'use strict';
  var counter = 1000;

  function toggleOptions(card) {
    var type = card.querySelector('[data-type]');
    var options = card.querySelector('[data-options]');
    if (!type || !options) return;
    options.hidden = ['select', 'options', 'multiple'].indexOf(type.value) === -1;
  }

  document.addEventListener('click', function (ev) {
    if (ev.target.closest('[data-print]')) {
      window.print();
      return;
    }
    var button = ev.target.closest('[data-add]');
    if (button) {
      var kind = button.getAttribute('data-add');
      var template = document.getElementById('template-' + kind);
      var target = document.querySelector('[data-rows="' + kind + '"]');
      if (!template || !target) return;
      var html = template.innerHTML.replace(/__I__/g, String(counter++));
      target.insertAdjacentHTML('beforeend', html);
      if (target.hasAttribute('data-sortable')) prepareSorting(target, false);
      var added = target.lastElementChild;
      var first = added && added.querySelector('input:not([type=hidden]), select');
      if (first) first.focus();
      return;
    }
    var danger = ev.target.closest('[data-confirm]');
    if (danger && !window.confirm(danger.getAttribute('data-confirm'))) {
      ev.preventDefault();
    }
  });

  document.addEventListener('change', function (ev) {
    if (ev.target.matches('[data-type]')) {
      toggleOptions(ev.target.closest('[data-field]'));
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
    list.querySelectorAll('[data-drag]').forEach(function (handle) { handle.hidden = false; });
    var cards = Array.prototype.filter.call(list.children, function (c) { return c.matches('[data-field]'); });
    cards.forEach(function (card, index) {
      var position = card.querySelector('[data-position]');
      if (position) position.value = (index + 1) * 10;
    });
    if (changed) {
      var hint = list.closest('section') && list.closest('section').querySelector('[data-sort-hint]');
      if (hint) {
        hint.textContent = 'Reihenfolge geändert – bitte „Speichern“ klicken.';
        hint.classList.add('hint-warning');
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
    var handle = ev.target.closest('[data-sortable] [data-drag]');
    if (!handle || ev.button !== 0) return;
    ev.preventDefault();
    dragging = handle.closest('[data-field]');
    pointerY = ev.clientY;
    handle.setPointerCapture(ev.pointerId);
    dragging.classList.add('dragging');
    document.body.classList.add('sorting');
    scrollFrame = requestAnimationFrame(edgeScroll);
  });

  document.addEventListener('pointermove', function (ev) {
    if (!dragging) return;
    pointerY = ev.clientY;
    var list = dragging.parentNode;
    var under = document.elementFromPoint(ev.clientX, ev.clientY);
    var target = under && under.closest('[data-field]');
    if (!target || target === dragging || target.parentNode !== list) return;
    var cards = Array.prototype.slice.call(list.children);
    if (cards.indexOf(dragging) < cards.indexOf(target)) target.after(dragging);
    else target.before(dragging);
  });

  function drop() {
    if (!dragging) return;
    var list = dragging.parentNode;
    dragging.classList.remove('dragging');
    document.body.classList.remove('sorting');
    cancelAnimationFrame(scrollFrame);
    dragging = null;
    prepareSorting(list, true);
  }
  document.addEventListener('pointerup', drop);
  document.addEventListener('pointercancel', drop);

  // Tastatur: Anfasser fokussieren, Pfeiltasten schieben das Feld
  document.addEventListener('keydown', function (ev) {
    var handle = ev.target.closest && ev.target.closest('[data-sortable] [data-drag]');
    if (!handle || (ev.key !== 'ArrowUp' && ev.key !== 'ArrowDown')) return;
    ev.preventDefault();
    var card = handle.closest('[data-field]');
    var other = ev.key === 'ArrowUp' ? card.previousElementSibling : card.nextElementSibling;
    if (!other || !other.matches('[data-field]')) return;
    if (ev.key === 'ArrowUp') other.before(card);
    else other.after(card);
    handle.focus();
    prepareSorting(card.parentNode, true);
  });

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-field]').forEach(toggleOptions);
    document.querySelectorAll('[data-sortable]').forEach(function (list) { prepareSorting(list, false); });
  });
})();
