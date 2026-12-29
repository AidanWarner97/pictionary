'use strict';

let code = sessionStorage.getItem('draw-together-display') || '';
let polling = false;
let canvasState = null;
let phase = null;
let pollDelay = 1000;

function connect(roomCode) {
  const normalized = String(roomCode).trim().toUpperCase();
  if (!/^[A-F0-9]{8}$/.test(normalized)) {
    notice('Enter a valid room code.');
    return;
  }
  if (code !== normalized) canvasState = null;
  code = normalized;
  sessionStorage.setItem('draw-together-display', code);
  update().catch(error => notice(`Connection problem: ${error.message}`));
}

$('display-join').addEventListener('submit', event => {
  event.preventDefault();
  connect($('display-code').value);
});

async function update() {
  if (!code || polling) return;
  polling = true;
  try {
    const state = await request('state', {
      code, canvasVersion: canvasState?.canvasVersion, strokeCursor: canvasState?.cursor || 0
    });
    if (state.code !== code) return;
    canvasState = updateCanvasState(canvasState, state);
    pollDelay = state.phase === 'drawing' ? 100 : 1000;
    $('display-join').hidden = true;
    $('display-game').hidden = false;
    notice('');
    heading(state);
    $('board-wrap').hidden = state.phase !== 'drawing';
    $('display-details').hidden = state.phase === 'drawing';
    $('reveal').textContent = state.answer ? `The answer was: ${state.answer}` : '';
    const winnerBanner = $('winner-banner');
    const turnWinner = state.players.find(player => player.id === state.turnWinnerId);
    winnerBanner.hidden = true;
    if (state.phase === 'finished') {
      const highScore = Math.max(...state.players.map(player => player.score));
      const winners = state.players.filter(player => player.score === highScore).map(player => player.name);
      winnerBanner.textContent = `${winners.length > 1 ? 'Winners' : 'Winner'}: ${winners.join(', ')}`;
      winnerBanner.hidden = false;
      $('next').textContent = '';
    } else {
      if (state.phase === 'between' && turnWinner) {
        winnerBanner.textContent = `${turnWinner.name} got it!`;
        winnerBanner.hidden = false;
      }
      $('next').textContent = state.nextDrawer ? `Next drawer: ${state.nextDrawer}` : '';
    }
    if (state.phase === 'drawing') {
      if (canvasState.reset || phase !== 'drawing') {
        renderStrokes($('board'), canvasState.strokes);
      } else {
        state.strokes.forEach(stroke => drawStroke($('board'), stroke.data));
      }
    }
    phase = state.phase;
  } catch (error) {
    if (error.code === 'ROOM_NOT_FOUND') {
      code = '';
      sessionStorage.removeItem('draw-together-display');
      canvasState = null;
      phase = null;
      pollDelay = 1000;
      $('display-game').hidden = true;
      $('display-join').hidden = false;
      $('room-label').textContent = '';
    }
    throw error;
  } finally {
    polling = false;
  }
}

function receiveMessage(data) {
  try {
    const message = typeof data === 'string' ? JSON.parse(data) : data;
    if (message && typeof message.code === 'string') connect(message.code);
  } catch {
    notice('The screen received an invalid connection message.');
  }
}

if (navigator.presentation && navigator.presentation.receiver) {
  navigator.presentation.receiver.connectionList.then(list => {
    function listen(connection) {
      connection.addEventListener('message', event => receiveMessage(event.data));
      connection.addEventListener('close', () => notice('Presentation disconnected. The room display will keep updating.'));
    }
    list.connections.forEach(listen);
    list.addEventListener('connectionavailable', event => listen(event.connection));
  }).catch(() => notice('Could not connect the presentation receiver.'));
}

if (new URLSearchParams(location.search).get('cast') === '1') {
  const script = document.createElement('script');
  script.src = 'https://www.gstatic.com/cast/sdk/libs/caf_receiver/v3/cast_receiver_framework.js';
  script.onload = () => {
    const context = cast.framework.CastReceiverContext.getInstance();
    context.addCustomMessageListener('urn:x-cast:uk.co.awarner.pictionary', event => receiveMessage(event.data));
    context.start();
  };
  script.onerror = () => notice('Could not load the Google Cast receiver.');
  document.head.append(script);
}

async function poll() {
  try {
    if (code) await update();
  } catch (error) {
    pollDelay = 1000;
    notice(`Connection problem: ${error.message}`);
  }
  setTimeout(poll, pollDelay);
}

function connectFromFragment() {
  const roomFromUrl = new URLSearchParams(location.hash.slice(1)).get('room');
  if (roomFromUrl === null) return;
  history.replaceState(null, '', location.pathname + location.search);
  sessionStorage.removeItem('draw-together-display');
  code = '';
  canvasState = null;
  phase = null;
  pollDelay = 1000;
  $('display-join').hidden = false;
  $('display-game').hidden = true;
  $('room-label').textContent = '';
  connect(roomFromUrl);
}

window.addEventListener('hashchange', connectFromFragment);
connectFromFragment();
poll();
