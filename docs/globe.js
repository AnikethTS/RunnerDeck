// A globe with the country outlines and a pin for each place a server is
// available. It draws with plain SVG from the data in globe-data.js, loads
// nothing from outside and stores nothing. Add a place by adding a line to
// LOCATIONS and a button in enterprise.html. `country` is the ISO 3166-1
// numeric code the outline data uses.
(function () {
  'use strict';

  var LOCATIONS = [
    // `zoom` is how far the camera moves in when the place is picked.
    { id: 'in', name: 'India', country: '356', lat: 20.6, lon: 78.9, zoom: 2.9 },
    { id: 'us', name: 'United States', country: '840', lat: 39.8, lon: -98.6, zoom: 2.1 },
    { id: 'de', name: 'Germany', country: '276', lat: 51.2, lon: 10.4, zoom: 5.2 },
    { id: 'sg', name: 'Singapore', country: '702', lat: 1.35, lon: 103.8, zoom: 9 },
  ];

  var SVG = 'http://www.w3.org/2000/svg';
  var CX = 200;
  var CY = 200;
  var R = 170;
  var HOME_TILT = 22;
  var RAD = Math.PI / 180;

  var svg = document.getElementById('globe');
  if (!svg) {
    return;
  }
  var buttons = Array.prototype.slice.call(document.querySelectorAll('[data-location]'));
  var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var data = window.RunnerDeckLand || { scale: 10, countries: {} };

  function vector(lat, lon) {
    var phi = lat * RAD;
    var lam = lon * RAD;
    return [Math.cos(phi) * Math.cos(lam), Math.cos(phi) * Math.sin(lam), Math.sin(phi)];
  }

  // Each outline is stored as steps from the previous point. Turn them into
  // unit vectors once, because every frame only rotates them.
  var shapes = [];
  Object.keys(data.countries).forEach(function (code) {
    data.countries[code].forEach(function (flat) {
      var x = 0;
      var y = 0;
      var points = [];
      for (var i = 0; i < flat.length; i += 2) {
        x += flat[i];
        y += flat[i + 1];
        points.push(vector(y / data.scale, x / data.scale));
      }
      shapes.push({ code: code, points: points });
    });
  });

  var turn = LOCATIONS[0].lon;
  var tilt = HOME_TILT * Math.PI / 180;
  var zoom = 1;
  var selected = LOCATIONS[0];
  var paused = false;
  var resumeTimer = null;
  // Stop turning while someone is using the globe, then carry on a moment later.
  function pauseFor(ms) {
    paused = true;
    window.clearTimeout(resumeTimer);
    if (ms) {
      resumeTimer = window.setTimeout(function () { paused = false; }, ms);
    }
  }

  // The view: x to the right, y up, z toward the viewer.
  function basis() {
    var lam = turn * RAD;
    return {
      right: [-Math.sin(lam), Math.cos(lam), 0],
      up: [-Math.sin(tilt) * Math.cos(lam), -Math.sin(tilt) * Math.sin(lam), Math.cos(tilt)],
      eye: [Math.cos(tilt) * Math.cos(lam), Math.cos(tilt) * Math.sin(lam), Math.sin(tilt)],
    };
  }

  function dot(a, b) {
    return a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
  }

  function toView(p, b) {
    return [dot(p, b.right), dot(p, b.up), dot(p, b.eye)];
  }

  function screen(p) {
    return (CX + R * zoom * p[0]).toFixed(1) + ' ' + (CY - R * zoom * p[1]).toFixed(1);
  }

  // Points along the edge of the globe from one crossing to the other, the
  // short way round.
  function limb(from, to, out) {
    var a = Math.atan2(from[1], from[0]);
    var d = Math.atan2(to[1], to[0]) - a;
    while (d > Math.PI) { d -= 2 * Math.PI; }
    while (d < -Math.PI) { d += 2 * Math.PI; }
    var steps = Math.max(1, Math.ceil(Math.abs(d) / (6 * RAD)));
    for (var i = 1; i < steps; i++) {
      var t = a + d * i / steps;
      out.push([Math.cos(t), Math.sin(t), 0]);
    }
  }

  function crossing(a, b) {
    var t = a[2] / (a[2] - b[2]);
    var p = [a[0] + t * (b[0] - a[0]), a[1] + t * (b[1] - a[1]), 0];
    var len = Math.sqrt(p[0] * p[0] + p[1] * p[1]) || 1;
    return [p[0] / len, p[1] / len, 0];
  }

  // The part of one outline that faces us, as an SVG path, or '' if none does.
  function outline(points, b) {
    var view = points.map(function (p) { return toView(p, b); });
    var seen = 0;
    view.forEach(function (p) { if (p[2] > 0) { seen++; } });
    if (seen === 0) {
      return '';
    }
    var out = [];
    if (seen === view.length) {
      out = view;
    } else {
      var exit = null;
      var firstEntry = null;
      for (var i = 0; i < view.length; i++) {
        var a = view[i];
        var n = view[(i + 1) % view.length];
        if (a[2] > 0) {
          out.push(a);
        }
        if ((a[2] > 0) !== (n[2] > 0)) {
          var c = crossing(a, n);
          if (a[2] > 0) {
            out.push(c);
            exit = c;
          } else {
            if (exit) {
              limb(exit, c, out);
            } else {
              firstEntry = c;
            }
            out.push(c);
          }
        }
      }
      if (exit && firstEntry) {
        limb(exit, firstEntry, out);
      }
    }
    return 'M' + out.map(screen).join('L') + 'Z';
  }

  function graticule(b) {
    var d = '';
    function trace(list) {
      var pen = false;
      list.forEach(function (p) {
        if (p[2] > 0) {
          d += (pen ? 'L' : 'M') + screen(p);
          pen = true;
        } else {
          pen = false;
        }
      });
    }
    var lat;
    var lon;
    for (lat = -60; lat <= 60; lat += 30) {
      var ring = [];
      for (lon = -180; lon <= 180; lon += 6) {
        ring.push(toView(vector(lat, lon), b));
      }
      trace(ring);
    }
    for (lon = -180; lon < 180; lon += 30) {
      var line = [];
      for (lat = -90; lat <= 90; lat += 6) {
        line.push(toView(vector(lat, lon), b));
      }
      trace(line);
    }
    return d;
  }

  function el(name, attrs) {
    var node = document.createElementNS(SVG, name);
    Object.keys(attrs || {}).forEach(function (k) { node.setAttribute(k, attrs[k]); });
    return node;
  }

  var hot = {};
  LOCATIONS.forEach(function (l) { hot[l.country] = true; });

  var disc = el('circle', { cx: CX, cy: CY, r: R, 'class': 'globe-disc' });
  var grid = el('path', { 'class': 'globe-grid', fill: 'none' });
  var land = el('path', { 'class': 'globe-land' });
  var served = el('path', { 'class': 'globe-hot' });
  var rim = el('circle', { cx: CX, cy: CY, r: R, 'class': 'globe-rim', fill: 'none' });
  var pins = el('g', {});
  // Zooming in pushes the world past the edge of the globe, so it is clipped
  // to the circle. The round frame itself never changes size.
  var defs = el('defs', {});
  var clip = el('clipPath', { id: 'globe-clip' });
  clip.appendChild(el('circle', { cx: CX, cy: CY, r: R }));
  defs.appendChild(clip);
  var world = el('g', { 'clip-path': 'url(#globe-clip)' });
  [grid, land, served, pins].forEach(function (n) { world.appendChild(n); });
  [defs, disc, world, rim].forEach(function (n) { svg.appendChild(n); });

  function draw() {
    var b = basis();
    var plain = '';
    var marked = '';
    shapes.forEach(function (s) {
      var d = outline(s.points, b);
      if (d !== '') {
        if (hot[s.code]) { marked += d; } else { plain += d; }
      }
    });
    grid.setAttribute('d', graticule(b));
    land.setAttribute('d', plain);
    served.setAttribute('d', marked);

    pins.textContent = '';
    LOCATIONS.forEach(function (place) {
      var p = toView(vector(place.lat, place.lon), b);
      if (p[2] <= 0.05) {
        return;
      }
      var on = place === selected;
      var group = el('g', { 'class': 'globe-pin' + (on ? ' on' : '') });
      var at = screen(p).split(' ');
      group.appendChild(el('circle', { cx: at[0], cy: at[1], r: on ? 7 : 5, 'class': 'globe-dot' }));
      if (on && zoom > 1.5) {
        group.appendChild(el('circle', { cx: at[0], cy: at[1], r: 13, 'class': 'globe-ping' }));
      }
      if (p[2] > 0.3) {
        var label = el('text', { x: (parseFloat(at[0]) + 11).toFixed(1), y: (parseFloat(at[1]) + 4).toFixed(1), 'class': 'globe-label' });
        label.textContent = place.name;
        group.appendChild(label);
      }
      pins.appendChild(group);
    });
  }

  function select(place) {
    selected = place;
    buttons.forEach(function (b) {
      b.setAttribute('aria-pressed', b.getAttribute('data-location') === place.id ? 'true' : 'false');
    });
  }

  function ease(t) {
    return t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2;
  }

  // Moves the camera to a new turn, tilt and zoom. Zoom moves in log space so
  // it feels even all the way in. `done` runs when it arrives.
  var tween = null;
  function fly(to, ms, done) {
    if (tween) { window.cancelAnimationFrame(tween.id); }
    var from = { turn: turn, tilt: tilt, zoom: zoom };
    var spin = ((to.turn - from.turn + 540) % 360) - 180;
    var started = null;
    var state = { id: 0 };
    tween = state;
    function step(now) {
      if (started === null) { started = now; }
      var t = Math.min(1, (now - started) / ms);
      var k = ease(t);
      turn = (from.turn + spin * k + 360) % 360;
      tilt = from.tilt + (to.tilt - from.tilt) * k;
      zoom = Math.exp(Math.log(from.zoom) + (Math.log(to.zoom) - Math.log(from.zoom)) * k);
      draw();
      if (t < 1) {
        state.id = window.requestAnimationFrame(step);
      } else {
        tween = null;
        if (done) { done(); }
      }
    }
    state.id = window.requestAnimationFrame(step);
  }

  var holdTimer = null;
  var dragFrom = null;

  function zoomOut(ms) {
    window.clearTimeout(holdTimer);
    fly({ turn: turn, tilt: HOME_TILT * RAD, zoom: 1 }, ms, function () {
      if (dragFrom === null) { pauseFor(1500); }
    });
  }

  // Turn to the place, zoom in on it, hold for a moment, then zoom back out.
  function choose(place) {
    select(place);
    window.clearTimeout(holdTimer);
    if (reduced || !window.requestAnimationFrame) {
      turn = place.lon;
      draw();
      return;
    }
    pauseFor(0);
    fly({ turn: place.lon, tilt: Math.max(-0.9, Math.min(0.9, place.lat * RAD)), zoom: place.zoom }, 1700, function () {
      holdTimer = window.setTimeout(function () { zoomOut(1500); }, 1800);
    });
  }

  buttons.forEach(function (b) {
    b.addEventListener('click', function () {
      var place = LOCATIONS.filter(function (l) { return l.id === b.getAttribute('data-location'); })[0];
      if (place) {
        choose(place);
      }
    });
  });

  // Drag to turn it. Grabbing the globe while it is zoomed in lets go of the zoom.
  svg.addEventListener('pointerdown', function (e) {
    dragFrom = e.clientX;
    pauseFor(0);
    if (zoom > 1.02 || tween) { zoomOut(600); pauseFor(0); }
    if (svg.setPointerCapture) { svg.setPointerCapture(e.pointerId); }
  });
  svg.addEventListener('pointermove', function (e) {
    if (dragFrom === null) { return; }
    turn = (turn - (e.clientX - dragFrom) * 0.4 / zoom + 360) % 360;
    dragFrom = e.clientX;
    draw();
  });
  ['pointerup', 'pointercancel'].forEach(function (name) {
    svg.addEventListener(name, function () {
      if (dragFrom !== null) { pauseFor(2000); }
      dragFrom = null;
    });
  });

  draw();
  if (!reduced && window.requestAnimationFrame) {
    var last = null;
    var frame = function (now) {
      if (last !== null && !paused && document.visibilityState === 'visible' && now - last > 30) {
        turn = (turn + (now - last) * 0.006) % 360;
        draw();
        last = now;
      } else if (last === null || paused) {
        last = now;
      }
      window.requestAnimationFrame(frame);
    };
    window.requestAnimationFrame(frame);
  }

  window.RunnerDeckGlobe = { locations: LOCATIONS };
})();
