// Plan prices in each currency. These are fixed prices we set, not live
// conversions, so a price does not change from one day to the next. The page
// loads showing US dollars; this only swaps the numbers when you pick another
// currency. It makes no network request and stores nothing.
(function () {
  'use strict';

  var PRICES = {
    USD: { symbol: '$', digits: 2, linux: 14.99, windows: 29, linuxSmall: 8.99, windowsSmall: 19 },
    EUR: { symbol: '\u20ac', digits: 2, linux: 13.99, windows: 26.99, linuxSmall: 8.49, windowsSmall: 17.99 },
    INR: { symbol: '\u20b9', digits: 0, linux: 1399, windows: 2699, linuxSmall: 839, windowsSmall: 1769 },
    SGD: { symbol: 'S$', digits: 2, linux: 19.5, windows: 37.9, linuxSmall: 11.7, windowsSmall: 24.9 },
  };

  var buttons = Array.prototype.slice.call(document.querySelectorAll('[data-currency]'));
  var amounts = Array.prototype.slice.call(document.querySelectorAll('[data-price]'));
  if (buttons.length === 0 || amounts.length === 0) {
    return;
  }

  function format(code, value) {
    var c = PRICES[code];
    var digits = Number.isInteger(value) ? 0 : c.digits;
    var text = value.toLocaleString('en-US', { minimumFractionDigits: digits, maximumFractionDigits: digits });
    return c.symbol + text;
  }

  function show(code) {
    if (!PRICES[code]) {
      return;
    }
    amounts.forEach(function (node) {
      node.textContent = format(code, PRICES[code][node.getAttribute('data-price')]);
    });
    buttons.forEach(function (b) {
      b.setAttribute('aria-pressed', b.getAttribute('data-currency') === code ? 'true' : 'false');
    });
  }

  buttons.forEach(function (b) {
    b.addEventListener('click', function () { show(b.getAttribute('data-currency')); });
  });

  window.RunnerDeckPrices = { prices: PRICES, format: format };
})();
