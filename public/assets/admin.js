// Admin-Bereich: Zeilen hinzufügen, Optionsfeld je nach Typ ein-/ausblenden, Rückfragen vor dem Löschen.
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

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-feld]').forEach(toggleOptions);
  });
})();
