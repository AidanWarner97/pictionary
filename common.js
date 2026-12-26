'use strict';

const $ = id => document.getElementById(id);

async function request(action, data = {}, token = '') {
  const response = await fetch('api.php', {
    method: 'POST',
    headers: {'Content-Type': 'application/json', 'X-Game-Token': token},
    body: JSON.stringify({action, ...data})
  });
  let result;
  try {
    result = await response.json();
  } catch {
    throw new Error('The server returned an invalid response.');
  }
  if (!response.ok) {
    const error = new Error(result.error || 'The request failed.');
    error.code = result.code;
    throw error;
  }
  return result;
}

function notice(message) {
  $('notice').textContent = message;
}

function scores(state) {
  const list = $('scores');
  list.replaceChildren();
  const highScore = Math.max(...state.players.map(player => player.score));
  [...state.players].sort((a, b) => b.score - a.score).forEach(player => {
    const item = document.createElement('li');
    if ((state.phase === 'between' && player.id === state.turnWinnerId)
        || (state.phase === 'finished' && player.score === highScore)) {
      item.classList.add('score-winner');
    }
    const name = document.createElement('span');
    const points = document.createElement('strong');
    name.textContent = player.name;
    points.textContent = player.score;
    item.append(name, points);
    list.append(item);
  });
}

function renderStrokes(canvas, strokes) {
  const context = canvas.getContext('2d');
  context.clearRect(0, 0, canvas.width, canvas.height);
  strokes.forEach(stroke => drawStroke(canvas, stroke));
}

function updateCanvasState(previous, state) {
  const reset = !previous || previous.canvasVersion !== state.canvasVersion;
  const strokes = reset ? [] : previous.strokes;
  let cursor = reset ? 0 : previous.cursor;
  for (const stroke of state.strokes) {
    strokes.push(stroke.data);
    cursor = stroke.id;
  }
  return {canvasVersion: state.canvasVersion, cursor, strokes, reset};
}

function drawStroke(canvas, stroke) {
  if (!stroke.points.length) return;
  const ctx = canvas.getContext('2d');
  ctx.strokeStyle = stroke.color;
  ctx.fillStyle = stroke.color;
  ctx.lineWidth = stroke.width;
  ctx.lineCap = 'round';
  ctx.lineJoin = 'round';
  const [x, y] = stroke.points[0];
  ctx.beginPath();
  ctx.moveTo(x * canvas.width, y * canvas.height);
  if (stroke.points.length === 1) {
    ctx.arc(x * canvas.width, y * canvas.height, stroke.width / 2, 0, Math.PI * 2);
    ctx.fill();
    return;
  }
  stroke.points.slice(1).forEach(point => ctx.lineTo(point[0] * canvas.width, point[1] * canvas.height));
  ctx.stroke();
}

function heading(state) {
  const labels = {
    lobby: ['Waiting room', 'Get everyone together'],
    choosing: ['Up next', `${state.drawer} is choosing a word`],
    drawing: ['Time to draw', `${state.drawer} is drawing`],
    between: ['Turn complete', state.nextDrawer ? `Next up: ${state.nextDrawer}` : 'That was the last turn!'],
    finished: ['Game over', 'Final scores']
  };
  $('phase-label').textContent = labels[state.phase][0];
  $('game-title').textContent = labels[state.phase][1];
  $('timer').textContent = state.remaining === null ? '' : `${Math.floor(state.remaining / 60)}:${String(state.remaining % 60).padStart(2, '0')}`;
  $('room-label').textContent = `Room ${state.code}`;
  $('fireworks').hidden = state.phase !== 'finished';
  scores(state);
}
