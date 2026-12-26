'use strict';

let credentials;
try {
  credentials = JSON.parse(localStorage.getItem('draw-together') || 'null');
} catch {
  credentials = null;
}
let state = null;
let viewKey = '';
let polling = false;
let castLoaded = false;
let drawing = false;
let pointerId = null;
let points = [];
let currentStroke = null;
let strokeQueue = Promise.resolve();
let canvasState = null;
const canvas = $('board');

function element(tag, text, className) {
  const node = document.createElement(tag);
  if (text !== undefined) node.textContent = text;
  if (className) node.className = className;
  return node;
}

function button(text, handler, className = '') {
  const node = element('button', text, className);
  node.type = 'button';
  node.addEventListener('click', handler);
  return node;
}

function saveCredentials(value) {
  credentials = value;
  localStorage.setItem('draw-together', JSON.stringify(value));
  viewKey = '';
}

async function act(action, data = {}) {
  const result = await request(action, {code: credentials.code, turn: state?.turn, ...data}, credentials.token);
  await update();
  return result;
}

function safely(fn) {
  return async (...args) => {
    try {
      notice('');
      await fn(...args);
    } catch (error) {
      notice(error.message || 'An unexpected error occurred.');
    }
  };
}

$('mode').addEventListener('change', () => {
  $('seconds-field').hidden = $('mode').value === 'manual';
});
$('create-form').addEventListener('submit', safely(async event => {
  event.preventDefault();
  const fields = new FormData(event.currentTarget);
  const result = await request('create', Object.fromEntries(fields));
  saveCredentials(result);
  await update();
}));
$('join-form').addEventListener('submit', safely(async event => {
  event.preventDefault();
  const fields = Object.fromEntries(new FormData(event.currentTarget));
  const code = fields.code.trim().toUpperCase();
  const result = await request('join', {...fields, code});
  saveCredentials({code, token: result.token});
  await update();
}));
$('leave').addEventListener('click', () => {
  if (!confirm('Leave this room on this device? You cannot restore this player without this device.')) return;
  localStorage.removeItem('draw-together');
  credentials = null;
  state = null;
  canvasState = null;
  document.body.classList.remove('drawing-mode');
  $('game').hidden = true;
  $('welcome').hidden = false;
  $('room-label').textContent = '';
});

function controlForm(label, fieldName, submitText, callback) {
  const form = element('form', undefined, 'actions');
  const wrapper = element('label', label);
  const input = document.createElement('input');
  input.name = fieldName;
  input.required = true;
  input.maxLength = fieldName === 'answer' || fieldName === 'guess' ? 160 : 60;
  input.autocomplete = 'off';
  wrapper.append(input);
  const submit = element('button', submitText);
  form.append(wrapper, submit);
  form.addEventListener('submit', safely(async event => {
    event.preventDefault();
    await callback(input.value);
    input.value = '';
  }));
  return {form, input};
}

function startForm(s) {
  const form = element('form', undefined, 'actions');
  const modeLabel = element('label', 'Game mode');
  const mode = document.createElement('select');
  mode.name = 'mode';
  [['timed', 'Timed guessing'], ['manual', 'Full manual']].forEach(([value, name]) => {
    const option = element('option', name);
    option.value = value;
    mode.append(option);
  });
  mode.value = s.mode;
  modeLabel.append(mode);
  const secondsLabel = element('label', 'Seconds per turn');
  const seconds = document.createElement('input');
  seconds.name = 'seconds';
  seconds.type = 'number';
  seconds.min = 1;
  seconds.max = 3600;
  seconds.required = true;
  seconds.value = s.secondsPerTurn;
  secondsLabel.append(seconds);
  const turnsLabel = element('label', 'Turns per player');
  const turns = document.createElement('input');
  turns.name = 'turns';
  turns.type = 'number';
  turns.min = 1;
  turns.max = 50;
  turns.required = true;
  turns.value = s.turnsPerPlayer;
  turnsLabel.append(turns);
  const updateMode = () => {
    secondsLabel.hidden = mode.value === 'manual';
    seconds.disabled = mode.value === 'manual';
  };
  mode.addEventListener('change', updateMode);
  updateMode();
  form.append(modeLabel, secondsLabel, turnsLabel, element('button', 'Start game'));
  form.addEventListener('submit', safely(async event => {
    event.preventDefault();
    await act('start', {
      mode: mode.value,
      seconds: seconds.disabled ? s.secondsPerTurn : Number(seconds.value),
      turns: Number(turns.value)
    });
  }));
  return form;
}

function renderControls(s) {
  const controls = $('controls');
  controls.replaceChildren();
  if (s.phase === 'lobby') {
    controls.append(element('h2', 'Players are joining'));
    controls.append(element('p', `Share room code ${s.code}. Players can join on their devices.`));
    if (s.isHost) {
      const add = controlForm('Add someone on this tablet', 'name', 'Add player', name => act('add', {name}));
      controls.append(add.form, element('h3', 'Game settings'), startForm(s));
    } else controls.append(element('p', 'The host will start the game when everyone is ready.'));
  } else if (s.phase === 'choosing') {
    controls.append(element('h2', s.isDrawer ? 'Choose your word privately' : 'Getting ready'));
    if (s.isDrawer) {
      controls.append(element('p', 'Pick a suggestion or type your own. Don’t write the answer in your drawing!'));
      const suggestions = element('div', undefined, 'suggestions');
      (s.suggestions || []).forEach(word => suggestions.append(button(word, safely(() => act('choose', {answer: word})))));
      const choice = controlForm('Or enter your own', 'answer', 'Start drawing', answer => act('choose', {answer}));
      controls.append(suggestions, choice.form);
    } else controls.append(element('p', 'The drawer is choosing their word.'));
    if (s.isHost) controls.append(button('Skip this turn', safely(() => act('giveup')), 'secondary'));
  } else if (s.phase === 'drawing') {
    if (s.isDrawer) {
      controls.append(element('h2', `Your word: ${s.answer}`), element('p', 'Keep it secret, and remember: no writing the answer.'));
    } else if (s.mode === 'timed' && s.myId) {
      controls.append(element('h2', 'What is it?'));
      const guess = controlForm('Your guess', 'guess', 'Guess', async value => {
        const result = await act('guess', {guess: value});
        if (!result.correct) notice('Not quite. Try another guess!');
      });
      controls.append(guess.form);
    } else controls.append(element('h2', s.mode === 'manual' ? 'Guess aloud!' : 'Watch and guess'));
    if (s.isHost) {
      const form = element('form', undefined, 'actions');
      const wrapper = element('label', 'Who guessed correctly?');
      const select = document.createElement('select');
      select.required = true;
      const placeholder = element('option', 'Select a player');
      placeholder.value = '';
      select.append(placeholder);
      s.players.filter(player => player.id !== s.drawerId).forEach(player => {
        const option = element('option', player.name);
        option.value = player.id;
        select.append(option);
      });
      wrapper.append(select);
      const submit = element('button', 'Guessed correctly');
      form.append(wrapper, submit);
      form.addEventListener('submit', safely(async event => {
        event.preventDefault();
        await act('correct', {playerId: Number(select.value)});
      }));
      controls.append(form, button('Give up', safely(() => act('giveup')), 'secondary'));
    }
  } else if (s.phase === 'between') {
    controls.append(element('h2', s.answer ? `The answer was: ${s.answer}` : 'Turn skipped'));
    controls.append(element('p', s.nextDrawer ? `Next drawer: ${s.nextDrawer}` : 'Everyone has finished drawing.'));
    if (s.isHost) controls.append(button(s.nextDrawer ? 'Next turn' : 'Final scores', safely(() => act('next'))));
  } else {
    const max = Math.max(...s.players.map(player => player.score));
    const winners = s.players.filter(player => player.score === max).map(player => player.name);
    controls.append(element('h2', winners.length > 1 ? 'It’s a tie!' : 'Winner!'));
    controls.append(element('p', winners.join(', ')));
    if (s.isHost) controls.append(button('Restart game', safely(() => act('restart'))));
  }
}

async function update() {
  if (!credentials || polling) return;
  polling = true;
  try {
    const next = await request('state', {
      code: credentials.code, canvasVersion: canvasState?.canvasVersion, strokeCursor: canvasState?.cursor || 0
    }, credentials.token);
    if (!credentials || next.code !== credentials.code) return;
    if (drawing && (next.phase !== 'drawing' || next.turn !== currentStroke.turn || !next.isDrawer)) {
      if (canvas.hasPointerCapture(pointerId)) canvas.releasePointerCapture(pointerId);
      drawing = false;
      pointerId = null;
      currentStroke = null;
      points = [];
    }
    state = next;
    canvasState = updateCanvasState(canvasState, state);
    $('welcome').hidden = true;
    $('game').hidden = false;
    heading(state);
    $('room-code').textContent = state.code;
    $('sharing').hidden = !state.isHost;
    $('board-wrap').hidden = state.phase !== 'drawing';
    $('tools').hidden = !(state.phase === 'drawing' && state.isDrawer);
    document.body.classList.toggle('drawing-mode', state.phase === 'drawing' && state.isDrawer);
    const key = `${state.phase}:${state.turn}:${state.isDrawer}:${state.isHost}:${state.myId}`;
    if (viewKey !== key) {
      renderControls(state);
      renderStrokes(canvas, canvasState.strokes);
      viewKey = key;
    } else if (!state.isDrawer || state.phase !== 'drawing' || canvasState.reset) {
      renderStrokes(canvas, canvasState.strokes);
    }
    if (state.isHost && state.castAppId && !castLoaded) setupCast(state.castAppId);
  } finally {
    polling = false;
  }
}

function position(event) {
  const rect = canvas.getBoundingClientRect();
  return [Math.max(0, Math.min(1, (event.clientX - rect.left) / rect.width)),
    Math.max(0, Math.min(1, (event.clientY - rect.top) / rect.height))];
}

function flushPoints() {
  if (!currentStroke || !points.length) return;
  const segment = {color: currentStroke.color, width: currentStroke.width, points: points.slice()};
  points = [points[points.length - 1]];
  const code = credentials.code;
  const token = credentials.token;
  const turn = currentStroke.turn;
  strokeQueue = strokeQueue.then(() => request('stroke', {code, turn, stroke: segment}, token))
    .catch(error => notice(`Drawing could not be saved: ${error.message}`));
}

canvas.addEventListener('pointerdown', event => {
  if (!state || !state.isDrawer || state.phase !== 'drawing' || drawing) return;
  event.preventDefault();
  canvas.setPointerCapture(event.pointerId);
  drawing = true;
  pointerId = event.pointerId;
  currentStroke = {color: $('colour').value, width: Number($('width').value), turn: state.turn};
  points = [position(event)];
  drawStroke(canvas, {...currentStroke, points});
});
canvas.addEventListener('pointermove', event => {
  if (!drawing || !canvas.hasPointerCapture(event.pointerId)) return;
  const next = position(event);
  drawStroke(canvas, {...currentStroke, points: [points[points.length - 1], next]});
  points.push(next);
  if (points.length >= 100) flushPoints();
});
function endStroke(event) {
  if (!drawing || !canvas.hasPointerCapture(event.pointerId)) return;
  flushPoints();
  drawing = false;
  pointerId = null;
  currentStroke = null;
  points = [];
}
canvas.addEventListener('pointerup', endStroke);
canvas.addEventListener('pointercancel', endStroke);
setInterval(() => { if (drawing && points.length > 1) flushPoints(); }, 150);
const colourInput = $('colour');
const swatches = document.querySelectorAll('.swatch');
function updateSwatches() {
  swatches.forEach(swatch => {
    swatch.setAttribute('aria-pressed', String(swatch.dataset.colour === colourInput.value.toLowerCase()));
  });
}
swatches.forEach(swatch => swatch.addEventListener('click', () => {
  colourInput.value = swatch.dataset.colour;
  updateSwatches();
}));
colourInput.addEventListener('input', updateSwatches);
colourInput.addEventListener('change', updateSwatches);
$('clear').addEventListener('click', safely(async () => {
  await strokeQueue;
  await act('clear');
  renderStrokes(canvas, []);
}));

$('present').addEventListener('click', safely(async () => {
  if (!('presentation' in navigator) || !window.PresentationRequest) {
    throw new Error('Presentation is not supported here. Try Google Cast or the TV-browser display.');
  }
  const roomCode = credentials.code;
  const displayUrl = new URL('display.html', location.href);
  displayUrl.hash = new URLSearchParams({room: roomCode}).toString();
  const presentation = new PresentationRequest(displayUrl.href);
  const connection = await presentation.start();
  connection.send(JSON.stringify({code: roomCode}));
  connection.addEventListener('close', () => notice('Presentation disconnected. Reconnect or use the TV-browser display.'));
  notice('Presentation connected.');
}));

function setupCast(appId) {
  castLoaded = true;
  window.__onGCastApiAvailable = available => {
    if (!available) {
      notice('Google Cast is unavailable. Try the TV-browser display.');
      return;
    }
    const context = cast.framework.CastContext.getInstance();
    context.addEventListener(cast.framework.CastContextEventType.SESSION_STATE_CHANGED, event => {
      if (event.sessionState === cast.framework.SessionState.SESSION_STARTED
          || event.sessionState === cast.framework.SessionState.SESSION_RESUMED) {
        const session = context.getCurrentSession();
        if (session && credentials) {
          session.sendMessage('urn:x-cast:uk.co.awarner.pictionary', {code: credentials.code})
            .then(() => notice('Connected to Google Cast.'))
            .catch(() => notice('Could not send the room to Google Cast. Try reconnecting.'));
        }
      } else if (event.sessionState === cast.framework.SessionState.SESSION_ENDED) {
        notice('Google Cast disconnected. Reconnect or use the TV-browser display.');
      }
    });
    context.setOptions({
      receiverApplicationId: appId,
      autoJoinPolicy: chrome.cast.AutoJoinPolicy.ORIGIN_SCOPED
    });
    $('cast').hidden = false;
  };
  const script = document.createElement('script');
  script.src = 'https://www.gstatic.com/cv/js/sender/v1/cast_sender.js?loadCastFramework=1';
  script.onerror = () => notice('Could not load Google Cast. Try the TV-browser display.');
  document.head.append(script);
}
$('cast').addEventListener('click', safely(async () => {
  const context = cast.framework.CastContext.getInstance();
  await context.requestSession();
}));

if (credentials) update().catch(error => notice(error.message));
setInterval(() => {
  if (credentials) update().catch(error => notice(`Connection problem: ${error.message}`));
}, 1000);
