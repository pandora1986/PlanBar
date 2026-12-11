// Terminauswahl: Tag und Monat im Kalender ohne Neuladen umschalten.
// Ohne JavaScript schicken dieselben Knöpfe das Formular ab und der Server zeigt den gewählten Tag.
(function () {
  'use strict';
  var picker = document.querySelector('.terminwahl');
  if (!picker) {
    return;
  }
  var narrow = window.matchMedia('(max-width: 620px)');

  function showMonth(month, focus) {
    var shown = null;
    picker.querySelectorAll('.monat').forEach(function (el) {
      el.hidden = el.dataset.monat !== month;
      if (!el.hidden) {
        shown = el;
      }
    });
    // Fokus auf den gleichen Pfeil im neuen Monat, sonst geht er verloren
    if (shown && focus) {
      var target = shown.querySelector('button.monat-nav.' + focus) || shown.querySelector('button.monat-nav');
      if (target) {
        target.focus();
      }
    }
  }

  function selectDay(day) {
    picker.querySelectorAll('.zeiten-tag').forEach(function (el) {
      el.hidden = el.dataset.tag !== day;
    });
    picker.querySelectorAll('.tag-knopf').forEach(function (b) {
      var selected = b.value === day;
      b.classList.toggle('ausgewaehlt', selected);
      b.setAttribute('aria-pressed', selected ? 'true' : 'false');
    });
    // Auf dem Handy stehen die Zeiten unter dem Kalender
    if (narrow.matches) {
      picker.querySelector('.zeiten').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }

  picker.addEventListener('click', function (e) {
    var b = e.target.closest('button[name="day"], button[name="month"]');
    if (!b) {
      return;
    }
    e.preventDefault();
    if (b.name === 'day') {
      selectDay(b.value);
    } else {
      showMonth(b.value, b.classList.contains('vor') ? 'vor' : 'zurueck');
    }
  });
})();
