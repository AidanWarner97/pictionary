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
  if (stroke.type === 'fill') {
    fillArea(canvas, stroke.points[0], stroke.color);
    return;
  }
  const ctx = canvas.getContext('2d');
  ctx.strokeStyle = stroke.color;
  ctx.fillStyle = stroke.color;
  ctx.lineWidth = stroke.width;
  ctx.lineCap = 'round';
  ctx.lineJoin = 'round';
  const [x, y] = stroke.points[0];
  ctx.beginPath();
  if (stroke.type === 'rectangle' || stroke.type === 'ellipse') {
    const [endX, endY] = stroke.points[1];
    const left = Math.min(x, endX) * canvas.width;
    const top = Math.min(y, endY) * canvas.height;
    const width = Math.abs(endX - x) * canvas.width;
    const height = Math.abs(endY - y) * canvas.height;
    if (stroke.type === 'rectangle') ctx.rect(left, top, width, height);
    else ctx.ellipse(left + width / 2, top + height / 2, width / 2, height / 2, 0, 0, Math.PI * 2);
    ctx.stroke();
    return;
  }
  ctx.moveTo(x * canvas.width, y * canvas.height);
  if (stroke.points.length === 1) {
    ctx.arc(x * canvas.width, y * canvas.height, stroke.width / 2, 0, Math.PI * 2);
    ctx.fill();
    return;
  }
  stroke.points.slice(1).forEach(point => ctx.lineTo(point[0] * canvas.width, point[1] * canvas.height));
  ctx.stroke();
}

function fillArea(canvas, point, color) {
  const ctx = canvas.getContext('2d');
  const {width, height} = canvas;
  const image = ctx.getImageData(0, 0, width, height);
  const data = image.data;
  const start = Math.min(height - 1, Math.floor(point[1] * height)) * width
    + Math.min(width - 1, Math.floor(point[0] * width));
  const visibleColor = index => {
    const alpha = data[index * 4 + 3] / 255;
    return [0, 1, 2].map(channel => Math.round(data[index * 4 + channel] * alpha + 255 * (1 - alpha)));
  };
  const target = visibleColor(start);
  const replacement = [1, 3, 5].map(offset => parseInt(color.slice(offset, offset + 2), 16));
  if (target.every((value, channel) => value === replacement[channel])) return;

  const visited = new Uint8Array(width * height);
  const stack = new Uint32Array(width * height);
  let length = 1;
  stack[0] = start;
  visited[start] = 1;
  const enqueue = index => {
    if (!visited[index]) {
      visited[index] = 1;
      stack[length++] = index;
    }
  };
  while (length) {
    const index = stack[--length];
    const offset = index * 4;
    const alpha = data[offset + 3] / 255;
    // Compare on white paper so transparent pixels and antialiased edges behave alike.
    let matches = true;
    for (let channel = 0; channel < 3; channel++) {
      if (Math.abs(data[offset + channel] * alpha + 255 * (1 - alpha) - target[channel]) > 24) {
        matches = false;
        break;
      }
    }
    if (!matches) continue;
    data[offset] = replacement[0];
    data[offset + 1] = replacement[1];
    data[offset + 2] = replacement[2];
    data[offset + 3] = 255;
    const x = index % width;
    if (x > 0) enqueue(index - 1);
    if (x < width - 1) enqueue(index + 1);
    if (index >= width) enqueue(index - width);
    if (index < width * (height - 1)) enqueue(index + width);
  }
  ctx.putImageData(image, 0, 0);
}

function positionFirework(burst) {
  burst.style.left = `${12 + Math.random() * 76}%`;
  burst.style.top = `${15 + Math.random() * 70}%`;
}

document.querySelectorAll('#fireworks span').forEach(burst => {
  burst.addEventListener('animationiteration', () => positionFirework(burst));
});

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
  const fireworks = $('fireworks');
  if (state.phase === 'finished' && fireworks.hidden) {
    Array.from(fireworks.children).forEach(positionFirework);
  }
  fireworks.hidden = state.phase !== 'finished';
  scores(state);
}
