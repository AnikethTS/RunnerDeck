// The runner cost calculator. It starts with an example filled in, which you
// can change or clear. It makes no network requests and stores nothing: every
// number comes from the form.
(function () {
  'use strict';

  var SYSTEMS = ['linux', 'windows', 'macos'];
  var NAMES = { linux: 'Linux', windows: 'Windows', macos: 'macOS' };

  function parse(value) {
    var text = String(value == null ? '' : value).trim().replace(',', '.');
    if (text === '') {
      return null;
    }
    var n = Number(text);
    return Number.isFinite(n) && n >= 0 ? n : null;
  }

  // input: { minutes: {linux, windows, macos}, rates: {...}, credit, own } as
  // the raw strings from the form.
  function calculate(input) {
    var hostedTotal = 0;
    var totalMinutes = 0;
    var missingRate = [];
    SYSTEMS.forEach(function (os) {
      var minutes = parse(input.minutes[os]) || 0;
      var rate = parse(input.rates[os]);
      if (minutes > 0 && rate === null) {
        missingRate.push(NAMES[os]);
      }
      if (minutes > 0 && rate !== null) {
        hostedTotal += minutes * rate;
        totalMinutes += minutes;
      }
    });
    var credit = parse(input.credit) || 0;
    var own = parse(input.own);
    var billed = Math.max(0, hostedTotal - credit);
    var result = {
      ready: totalMinutes > 0 && own !== null && missingRate.length === 0,
      missingRate: missingRate,
      hostedTotal: hostedTotal,
      credit: credit,
      billed: billed,
      own: own,
      difference: own === null ? null : billed - own,
      breakEvenMinutes: null,
    };
    if (hostedTotal > 0 && own !== null) {
      // The blended price per minute, then the usage at which hosted runners
      // cost what the plan's covered amount plus your own machine cost.
      result.breakEvenMinutes = ((own + credit) / hostedTotal) * totalMinutes;
    }
    return result;
  }

  function readForm() {
    function value(id) {
      var el = document.getElementById(id);
      return el ? el.value : '';
    }
    var input = { minutes: {}, rates: {}, credit: value('credit'), own: value('own') };
    SYSTEMS.forEach(function (os) {
      input.minutes[os] = value('minutes-' + os);
      input.rates[os] = value('rate-' + os);
    });
    return input;
  }

  var formatter = typeof Intl !== 'undefined'
    ? new Intl.NumberFormat(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    : null;

  function money(n, symbol) {
    var text = formatter ? formatter.format(n) : n.toFixed(2);
    return symbol + text;
  }

  function line(list, label, value) {
    var dt = document.createElement('dt');
    dt.textContent = label;
    var dd = document.createElement('dd');
    dd.textContent = value;
    list.appendChild(dt);
    list.appendChild(dd);
  }

  function render() {
    var target = document.getElementById('result');
    if (!target) {
      return;
    }
    var symbolEl = document.getElementById('currency');
    var symbol = symbolEl ? symbolEl.value.trim() : '';
    if (symbol !== '') {
      symbol += '\u00a0';
    }
    var r = calculate(readForm());
    target.textContent = '';

    var heading = document.createElement('h2');
    heading.textContent = 'Result';
    target.appendChild(heading);

    if (r.missingRate.length > 0) {
      var warn = document.createElement('p');
      warn.textContent = 'Enter a price per minute for ' + r.missingRate.join(' and ') + '.';
      target.appendChild(warn);
      return;
    }
    if (!r.ready) {
      var hint = document.createElement('p');
      hint.textContent = 'Enter your monthly minutes with a price per minute, and what your own machine costs per month.';
      target.appendChild(hint);
      return;
    }

    var big = document.createElement('p');
    big.className = 'big';
    var summary = document.createElement('p');
    if (r.difference > 0) {
      big.textContent = 'About ' + money(r.difference, symbol) + ' a month cheaper on your own machine';
      summary.textContent = 'That is about ' + money(r.difference * 12, symbol) + ' a year, before counting your time.';
    } else if (r.difference < 0) {
      big.textContent = 'Hosted runners are about ' + money(-r.difference, symbol) + ' a month cheaper';
      summary.textContent = 'At this usage a machine of your own does not pay off yet.';
    } else {
      big.textContent = 'Both cost the same';
      summary.textContent = 'Your own machine breaks even at this usage.';
    }
    target.appendChild(big);

    var list = document.createElement('dl');
    line(list, 'Hosted runners, before your plan', money(r.hostedTotal, symbol));
    line(list, 'Covered by your plan', money(Math.min(r.credit, r.hostedTotal), symbol));
    line(list, 'Hosted runners, what you pay', money(r.billed, symbol));
    line(list, 'Your own machine', money(r.own, symbol));
    if (r.breakEvenMinutes !== null) {
      line(list, 'Your own machine pays off above', Math.round(r.breakEvenMinutes).toLocaleString() + ' minutes a month');
    }
    target.appendChild(list);
    target.appendChild(summary);
  }

  var EXAMPLE = {
    'minutes-linux': '12000', 'rate-linux': '0.006',
    'minutes-windows': '2000', 'rate-windows': '0.01',
    'minutes-macos': '0', 'rate-macos': '0.062',
    credit: '18', currency: '$', own: '30',
  };

  function fill(values) {
    Object.keys(EXAMPLE).forEach(function (id) {
      var el = document.getElementById(id);
      if (el) {
        el.value = values ? values[id] : '';
      }
    });
    render();
  }

  var api = { calculate: calculate, example: EXAMPLE };
  if (typeof window !== 'undefined') {
    window.RunnerDeckCalculator = api;
    var form = document.getElementById('calc-form');
    if (form) {
      form.addEventListener('input', render);
      form.addEventListener('submit', function (e) { e.preventDefault(); render(); });
      var useExample = document.getElementById('use-example');
      var clearAll = document.getElementById('clear-all');
      if (useExample) { useExample.addEventListener('click', function () { fill(EXAMPLE); }); }
      if (clearAll) { clearAll.addEventListener('click', function () { fill(null); }); }
      render();
    }
  }
})();
