'use strict';

let credentials;
try {
  credentials = JSON.parse(localStorage.getItem('draw-together') || 'null');
} catch {
  credentials = null;
}
let state = null;
let viewKey = '';
let playerListKey = '';
let transfersKey = '';
let handoverTransfersKey = '';
let polling = false;
let castLoaded = false;
let drawing = false;
let pointerId = null;
let points = [];
let currentStroke = null;
let shapePreview = null;
let selectedTool = 'brush';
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
      $('handover-error').textContent = '';
      await fn(...args);
    } catch (error) {
      const message = error.message || 'An unexpected error occurred.';
      if ($('handover').open) $('handover-error').textContent = message;
      else notice(message);
    }
  };
}

$('mode').addEventListener('change', () => {
  $('seconds-field').hidden = $('mode').value === 'manual';
});
function applyInvite() {
  const inviteParams = new URLSearchParams(location.hash.slice(1));
  if (!inviteParams.has('join')) return;
  const inviteCode = inviteParams.get('join').trim().toUpperCase();
  if (/^[A-F0-9]{8}$/.test(inviteCode)) {
    $('join-form').elements.code.value = inviteCode;
    notice(credentials && credentials.code !== inviteCode
      ? 'This device is already in a room. Leave it before joining the invited room.' : '');
  } else {
    notice('The invitation contains an invalid room code.');
  }
}
applyInvite();
window.addEventListener('hashchange', applyInvite);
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
  if (!confirm('Leave this room on this device? You cannot restore its players or host control without this device.')) return;
  localStorage.removeItem('draw-together');
  credentials = null;
  state = null;
  canvasState = null;
  viewKey = '';
  playerListKey = '';
  transfersKey = '';
  handoverTransfersKey = '';
  if ($('handover').open) $('handover').close();
  document.body.classList.remove('drawing-mode');
  document.body.classList.remove('viewing-mode');
  $('game').hidden = true;
  $('welcome').hidden = false;
  $('room-label').textContent = '';
  applyInvite();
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
    const lobbyHeading = element('div', undefined, 'lobby-heading');
    lobbyHeading.append(element('h2', 'Players are joining'));
    const shareStatus = element('p');
    shareStatus.setAttribute('role', 'status');
    shareStatus.hidden = true;
    const linkLabel = element('label', 'Room link (copy it manually)');
    linkLabel.hidden = true;
    const linkInput = document.createElement('input');
    linkInput.id = 'invite-link';
    linkInput.readOnly = true;
    linkLabel.append(linkInput);
    const shareRoom = button('', safely(async () => {
      const invite = new URL('./', location.href);
      invite.hash = new URLSearchParams({join: s.code}).toString();
      const url = invite.href;
      shareStatus.textContent = '';
      shareStatus.hidden = true;
      linkLabel.hidden = true;
      const showLink = message => {
        shareStatus.textContent = message;
        shareStatus.hidden = false;
        linkInput.value = url;
        linkLabel.hidden = false;
        linkInput.focus();
        linkInput.select();
      };
      if (navigator.share) {
        try {
          await navigator.share({title: 'Draw Together', text: `Join my game of Draw Together! Room ${s.code}`, url});
        } catch (error) {
          if (error.name !== 'AbortError') showLink('Could not open sharing. Copy the room link below instead.');
        }
      } else if (navigator.clipboard?.writeText) {
        try {
          await navigator.clipboard.writeText(url);
          shareStatus.textContent = 'Room link copied.';
          shareStatus.hidden = false;
        } catch {
          showLink('Could not copy the room link. Copy it manually below.');
        }
      } else {
        showLink('Sharing and clipboard access are unavailable. Copy the room link below.');
      }
    }), 'secondary share-room');
    shareRoom.id = 'share-room';
    shareRoom.setAttribute('aria-label', 'Share room');
    shareRoom.title = 'Share room';
    const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    icon.setAttribute('viewBox', '0 0 24 24');
    icon.setAttribute('aria-hidden', 'true');
    const lines = document.createElementNS(icon.namespaceURI, 'path');
    lines.setAttribute('d', 'M6 12 18 5M6 12l12 7');
    lines.setAttribute('stroke', 'currentColor');
    lines.setAttribute('stroke-width', '2');
    icon.append(lines);
    [[6, 12], [18, 5], [18, 19]].forEach(([x, y]) => {
      const circle = document.createElementNS(icon.namespaceURI, 'circle');
      circle.setAttribute('cx', x);
      circle.setAttribute('cy', y);
      circle.setAttribute('r', '3');
      circle.setAttribute('fill', 'currentColor');
      icon.append(circle);
    });
    shareRoom.append(icon);
    lobbyHeading.append(shareRoom);
    controls.append(lobbyHeading, element('p', `Share room code ${s.code}. Players can join on their devices.`),
      shareStatus, linkLabel);
    if (s.isHost || s.myPlayerIds.length) {
      const add = controlForm('Add someone on this device', 'name', 'Add player', name => act('add', {name}));
      controls.append(add.form);
    }
    if (s.isHost) controls.append(element('h3', 'Game settings'), startForm(s));
    else controls.append(element('p', 'The host will start the game when everyone is ready.'));
  } else if (s.phase === 'choosing') {
    controls.append(element('h2', s.isDrawer ? 'Choose your word privately' : 'Getting ready'));
    if (s.isDrawer) {
      controls.append(element('p', 'Pick a suggestion or type your own. Don’t write the answer in your drawing!'));
      const suggestions = element('div', undefined, 'suggestions');
      (s.suggestions || []).forEach(word => suggestions.append(button(word, safely(() => act('choose', {answer: word})))));
      const choice = controlForm('Or enter your own', 'answer', 'Start drawing', answer => act('choose', {answer}));
      controls.append(suggestions, choice.form);
    } else controls.append(element('p', s.needsReady ? 'Waiting for the drawer to be ready.' : 'The drawer is choosing their word.'));
    if (s.isHost) controls.append(button('Skip this turn', safely(() => act('giveup')), 'secondary'));
  } else if (s.phase === 'drawing') {
    if (s.isDrawer) {
      controls.append(element('h2', `Your word: ${s.answer}`), element('p', 'Keep it secret, and remember: no writing the answer.'));
    } else if (s.mode === 'timed' && s.myPlayerIds.length && !s.handoverPending) {
      controls.append(element('h2', 'What is it?'));
      const guessers = s.players.filter(player => s.myPlayerIds.includes(player.id));
      const playerSelect = document.createElement('select');
      guessers.forEach(player => {
        const option = element('option', player.name);
        option.value = player.id;
        playerSelect.append(option);
      });
      const guess = controlForm('Your guess', 'guess', 'Guess', async value => {
        const result = await act('guess', {guess: value, playerId: Number(playerSelect.value)});
        if (!result.correct) notice('Not quite. Try another guess!');
      });
      if (guessers.length > 1) {
        const label = element('label', 'Who is guessing?');
        label.append(playerSelect);
        guess.form.prepend(label);
      }
      controls.append(guess.form);
    } else controls.append(element('h2', s.handoverPending ? 'Waiting for the drawer'
      : s.mode === 'manual' ? 'Guess aloud!' : 'Watch and guess'));
    if (s.isHost || s.isDrawer) {
      const label = element('h3', 'Who guessed correctly?');
      const list = element('ul', undefined, 'winner-list');
      s.players.filter(player => player.id !== s.drawerId).forEach(player => {
        const item = element('li');
        const award = button('Got it', safely(() => act('correct', {playerId: player.id})));
        award.setAttribute('aria-label', `Award a point to ${player.name}`);
        item.append(element('span', player.name), award);
        list.append(item);
      });
      controls.append(label, list);
    }
    if (s.isHost) controls.append(button('Give up', safely(() => act('giveup')), 'secondary'));
  } else if (s.phase === 'between') {
    controls.append(element('h2', s.answer ? `The answer was: ${s.answer}` : 'Turn skipped'));
    const winner = s.players.find(player => player.id === s.turnWinnerId);
    if (winner) controls.append(element('p', `${winner.name} got it!`, 'winner-banner'));
    controls.append(element('p', s.nextDrawer ? `Next drawer: ${s.nextDrawer}` : 'Everyone has finished drawing.'));
    if (s.isHost) controls.append(button(s.nextDrawer ? 'Next turn' : 'Final scores', safely(() => act('next'))));
  } else {
    const max = Math.max(...s.players.map(player => player.score));
    const winners = s.players.filter(player => player.score === max).map(player => player.name);
    controls.append(element('h2', winners.length > 1 ? 'It’s a tie!' : 'Winner!'));
    controls.append(element('p', winners.join(', '), 'winner-banner'));
    if (s.isHost) controls.append(button('Restart game', safely(() => act('restart'))));
  }
}

function renderPlayerManagement(s) {
  const section = $('player-management');
  section.hidden = !s.isHost && !s.myPlayerIds.length;
  if (section.hidden) return;
  const key = JSON.stringify([s.isHost, s.myPlayerIds, s.players.map(player => [player.id, player.name])]);
  if (key === playerListKey) return;
  playerListKey = key;
  const list = $('player-list');
  list.replaceChildren();
  s.players.filter(player => s.isHost || s.myPlayerIds.includes(player.id)).forEach(player => {
    const form = document.createElement('form');
    form.className = 'player-edit';
    const label = element('label', 'Player name');
    const input = document.createElement('input');
    input.value = player.name;
    input.required = true;
    input.maxLength = 60;
    label.append(input);
    const save = element('button', 'Rename', 'secondary');
    form.append(label, save);
    form.addEventListener('submit', safely(async event => {
      event.preventDefault();
      await act('rename', {playerId: player.id, name: input.value});
    }));
    if (s.isHost && player.id !== s.hostPlayerId) {
      form.append(button('Kick', safely(async () => {
        if (confirm(`Remove ${player.name} from the game?`)) await act('kick', {playerId: player.id});
      }), 'kick-button'));
    }
    list.append(form);
  });
  const otherPlayers = s.players.filter(player => !s.myPlayerIds.includes(player.id));
  if (otherPlayers.length) {
    const form = document.createElement('form');
    form.className = 'player-edit';
    const label = element('label', 'Move a player to this device');
    const select = document.createElement('select');
    otherPlayers.forEach(player => {
      const option = element('option', player.name);
      option.value = player.id;
      select.append(option);
    });
    label.append(select);
    form.append(label, element('button', 'Request move', 'secondary'));
    form.addEventListener('submit', safely(async event => {
      event.preventDefault();
      await act('transfer_request', {playerId: Number(select.value)});
    }));
    list.append(form);
  }
}

function transferApproval(transfer) {
  const card = element('section', undefined, 'card transfer');
  const target = transfer.targetPlayers.length ? transfer.targetPlayers.join(', ') : 'another device';
  card.append(element('p', `Move ${transfer.name} to the device used by ${target}?`));
  card.append(button('Approve move', safely(() => act('transfer_approve', {requestId: transfer.id}))),
    button('Decline', safely(() => act('transfer_decline', {requestId: transfer.id})), 'secondary'));
  return card;
}

function renderTransfers(s) {
  const key = JSON.stringify([s.incomingTransfers, s.outgoingTransfers]);
  if (key === transfersKey) return;
  transfersKey = key;
  const container = $('transfer-status');
  container.replaceChildren();
  container.hidden = !s.incomingTransfers.length && !s.outgoingTransfers.length;
  s.incomingTransfers.forEach(transfer => container.append(transferApproval(transfer)));
  s.outgoingTransfers.forEach(transfer => {
    const card = element('section', undefined, 'card transfer');
    const message = transfer.status === 'pending' ? `Waiting for ${transfer.name} to approve the move.`
      : transfer.status === 'approved' ? `${transfer.name} now uses this device.` : `${transfer.name}'s move was declined.`;
    card.append(element('p', message));
    const action = transfer.status === 'pending' ? 'transfer_cancel' : 'transfer_dismiss';
    card.append(button(transfer.status === 'pending' ? 'Cancel request' : 'Dismiss',
      safely(() => act(action, {requestId: transfer.id})), 'secondary'));
    container.append(card);
  });
}

function renderHandover(s) {
  const dialog = $('handover');
  const needed = s.needsReady && ['choosing', 'drawing'].includes(s.phase);
  if (!needed) {
    if (dialog.open) {
      dialog.close();
      $('handover-error').textContent = '';
    }
    return;
  }
  $('handover-title').textContent = `${s.drawer}, are you ready?`;
  $('handover-skip').hidden = !s.isHost;
  const key = JSON.stringify(s.incomingTransfers);
  if (key !== handoverTransfersKey) {
    handoverTransfersKey = key;
    $('handover-transfers').replaceChildren(...s.incomingTransfers.map(transferApproval));
  }
  if (!dialog.open) dialog.showModal();
}

$('handover').addEventListener('cancel', event => event.preventDefault());
$('ready').addEventListener('click', safely(() => act('ready')));
$('handover-skip').addEventListener('click', safely(() => act('giveup')));

async function update() {
  if (!credentials || polling) return;
  polling = true;
  try {
    const next = await request('state', {
      code: credentials.code, canvasVersion: canvasState?.canvasVersion, strokeCursor: canvasState?.cursor || 0
    }, credentials.token);
    if (!credentials || next.code !== credentials.code) return;
    if (drawing && (next.phase !== 'drawing' || next.turn !== currentStroke.turn || !next.isDrawer)) {
      cancelDrawing();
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
    document.body.classList.toggle('viewing-mode', state.phase === 'drawing' && !state.isDrawer);
    renderPlayerManagement(state);
    renderTransfers(state);
    renderHandover(state);
    const showRoster = ['between', 'finished'].includes(state.phase)
      || (state.phase === 'drawing' && (state.isHost || state.isDrawer || state.myPlayerIds.length));
    const key = JSON.stringify([state.phase, state.turn, state.isDrawer, state.needsReady, state.handoverPending, state.isHost, state.myPlayerIds,
      state.turnWinnerId, showRoster ? state.players.map(player => [player.id, player.name]) : null]);
    if (viewKey !== key) {
      renderControls(state);
      if (!drawing) renderStrokes(canvas, canvasState.strokes);
      viewKey = key;
    } else if (!drawing && canvasState.reset) {
      renderStrokes(canvas, canvasState.strokes);
    } else if (!drawing && !state.isDrawer) {
      state.strokes.forEach(stroke => drawStroke(canvas, stroke.data));
    }
    if (state.isHost && state.castAppId && !castLoaded) setupCast(state.castAppId);
  } catch (error) {
    if (!['PLAYER_REMOVED', 'ROOM_NOT_FOUND'].includes(error.code)) throw error;
    localStorage.removeItem('draw-together');
    credentials = null;
    state = null;
    canvasState = null;
    drawing = false;
    pointerId = null;
    currentStroke = null;
    shapePreview = null;
    points = [];
    viewKey = '';
    playerListKey = '';
    transfersKey = '';
    handoverTransfersKey = '';
    if ($('handover').open) $('handover').close();
    document.body.classList.remove('drawing-mode');
    document.body.classList.remove('viewing-mode');
    $('game').hidden = true;
    $('welcome').hidden = false;
    $('room-label').textContent = '';
    notice(error.message);
  } finally {
    polling = false;
  }
}

function position(event) {
  const rect = canvas.getBoundingClientRect();
  return [Math.max(0, Math.min(1, (event.clientX - rect.left) / rect.width)),
    Math.max(0, Math.min(1, (event.clientY - rect.top) / rect.height))];
}

function sendDrawing(segment, turn) {
  const code = credentials.code;
  const token = credentials.token;
  strokeQueue = strokeQueue.then(() => request('stroke', {code, turn, stroke: segment}, token))
    .catch(error => notice(`Drawing could not be saved: ${error.message}`));
}

function flushPoints() {
  if (!currentStroke || currentStroke.type !== 'brush' || !points.length) return;
  sendDrawing({color: currentStroke.color, width: currentStroke.width, points: points.slice()}, currentStroke.turn);
  points = [points[points.length - 1]];
}

function cancelDrawing() {
  if (shapePreview) canvas.getContext('2d').putImageData(shapePreview, 0, 0);
  const capturedPointer = pointerId;
  drawing = false;
  pointerId = null;
  currentStroke = null;
  shapePreview = null;
  points = [];
  if (capturedPointer !== null && canvas.hasPointerCapture(capturedPointer)) canvas.releasePointerCapture(capturedPointer);
}

canvas.addEventListener('pointerdown', event => {
  if (!state || !state.isDrawer || state.phase !== 'drawing' || drawing) return;
  event.preventDefault();
  const type = selectedTool;
  const stroke = {type, color: $('colour').value, width: Number($('width').value), points: [position(event)]};
  if (type === 'fill') {
    drawStroke(canvas, stroke);
    sendDrawing(stroke, state.turn);
    return;
  }
  canvas.setPointerCapture(event.pointerId);
  drawing = true;
  pointerId = event.pointerId;
  currentStroke = {...stroke, turn: state.turn};
  points = stroke.points;
  if (type === 'brush') drawStroke(canvas, {...currentStroke, points});
  else shapePreview = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height);
});
canvas.addEventListener('pointermove', event => {
  if (!drawing || !canvas.hasPointerCapture(event.pointerId)) return;
  const next = position(event);
  if (currentStroke.type !== 'brush') {
    points = [points[0], next];
    canvas.getContext('2d').putImageData(shapePreview, 0, 0);
    drawStroke(canvas, {...currentStroke, points});
    return;
  }
  drawStroke(canvas, {...currentStroke, points: [points[points.length - 1], next]});
  points.push(next);
  if (points.length >= 100) flushPoints();
});
function endStroke(event) {
  if (!drawing || !canvas.hasPointerCapture(event.pointerId)) return;
  if (currentStroke.type === 'brush') flushPoints();
  else if (event.type === 'pointerup') {
    points = [points[0], position(event)];
    canvas.getContext('2d').putImageData(shapePreview, 0, 0);
    const stroke = {type: currentStroke.type, color: currentStroke.color, width: currentStroke.width, points};
    drawStroke(canvas, stroke);
    sendDrawing(stroke, currentStroke.turn);
    shapePreview = null;
  }
  cancelDrawing();
}
canvas.addEventListener('pointerup', endStroke);
canvas.addEventListener('pointercancel', endStroke);
canvas.addEventListener('lostpointercapture', () => {
  if (drawing) {
    flushPoints();
    cancelDrawing();
  }
});
setInterval(() => { if (drawing && points.length > 1) flushPoints(); }, 150);
const drawingTools = document.querySelectorAll('.drawing-tool');
drawingTools.forEach(tool => tool.addEventListener('click', () => {
  selectedTool = tool.dataset.tool;
  drawingTools.forEach(button => button.setAttribute('aria-pressed', String(button === tool)));
}));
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
  if (drawing) {
    flushPoints();
    cancelDrawing();
  }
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
