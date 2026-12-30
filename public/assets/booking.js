// Terminauswahl: Tag und Monat im Kalender ohne Neuladen umschalten.
// Ohne JavaScript schicken dieselben Knöpfe das Formular ab und der Server zeigt den gewählten Tag.
(function () {
  'use strict';
  var picker = document.querySelector('.slot-picker');
  if (!picker) {
    return;
  }
  var narrow = window.matchMedia('(max-width: 620px)');

  function showMonth(month, focus) {
    var shown = null;
    picker.querySelectorAll('.month').forEach(function (el) {
      el.hidden = el.dataset.month !== month;
      if (!el.hidden) {
        shown = el;
      }
    });
    // Fokus auf den gleichen Pfeil im neuen Monat, sonst geht er verloren
    if (shown && focus) {
      var target = shown.querySelector('button.month-nav.' + focus) || shown.querySelector('button.month-nav');
      if (target) {
        target.focus();
      }
    }
  }

  function selectDay(day) {
    picker.querySelectorAll('.times-day').forEach(function (el) {
      el.hidden = el.dataset.day !== day;
    });
    picker.querySelectorAll('.day-btn').forEach(function (b) {
      var selected = b.value === day;
      b.classList.toggle('selected', selected);
      b.setAttribute('aria-pressed', selected ? 'true' : 'false');
    });
    // Auf dem Handy stehen die Zeiten unter dem Kalender
    if (narrow.matches) {
      picker.querySelector('.times').scrollIntoView({ behavior: 'smooth', block: 'start' });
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
      showMonth(b.value, b.classList.contains('next') ? 'next' : 'prev');
    }
  });
})();
