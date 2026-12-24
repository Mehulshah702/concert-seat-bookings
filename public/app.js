const SHOW = 1;
const $ = (id) => document.getElementById(id);
const money = (paise) => new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 0 }).format(paise / 100);

let show;                  // fixed layout
let seats = '';            // one letter per seat: F, H or S
let mine = { hold: null, bookings: [] };
let deadline = 0;          // when the hold ends, on this device's clock
let busy = false;
const selected = new Set();
const buttons = new Map(); // seat id -> button
const index = new Map();   // seat id -> position in the availability string
let payKey = null;         // idempotency key of the payment attempt in progress

async function api(path, method = 'GET', body, extraHeaders = {}) {
  const res = await fetch(`/api${path}`, {
    method, headers: { accept: 'application/json', ...(body && { 'content-type': 'application/json' }), ...extraHeaders }, body: body && JSON.stringify(body),
  });
  const data = await res.json();
  if (!res.ok) throw Object.assign(new Error(data.message), data);
  return data;
}

// crypto.randomUUID() only exists on https and localhost; this also works over a LAN address.
const newKey = () => Array.from(crypto.getRandomValues(new Uint32Array(4)), (n) => n.toString(16)).join('-');

function say(text = '', isError = false) {
  $('message').textContent = text;
  $('message').className = isError ? 'error' : '';
}

function el(tag, props = {}, ...children) {
  const node = Object.assign(document.createElement(tag), props);
  node.append(...children);
  return node;
}

const seatInfo = (id) => show.seats[index.get(id)];
const seatState = (id) => seats[index.get(id)];
const label = (id) => { const s = seatInfo(id); return `${s.row}${s.number}`; };

function buildMap() {
  $('show-name').textContent = show.name;
  $('show-info').textContent = `${show.venue}, ${new Date(show.startsAt).toLocaleDateString('en-IN', { dateStyle: 'full' })}`;
  let section, row, rowEl;
  for (const s of show.seats) {
    if (s.section !== section) {
      section = s.section;
      $('map').append(el('div', { className: 'section-title' }, el('strong', { textContent: section }), money(s.price)));
    }
    if (s.row !== row) {
      row = s.row;
      rowEl = el('div', { className: 'row' }, el('span', { textContent: row }));
      rowEl.style.setProperty('--n', show.seats.filter((x) => x.row === row).length);
      $('map').append(rowEl);
    }
    const button = el('button', { type: 'button', onclick: () => toggle(s.id) });
    buttons.set(s.id, button);
    rowEl.append(button);
  }
}

function toggle(id) {
  if (selected.has(id)) selected.delete(id);
  else if (selected.size >= show.maxSeats) return say(`You can pick at most ${show.maxSeats} seats.`, true);
  else selected.add(id);
  say();
  render();
}

function renderMap() {
  const owned = new Set(mine.bookings.flatMap((b) => b.seatIds));
  const held = new Set(mine.hold?.seatIds);
  for (const [id, button] of buttons) {
    const state = owned.has(id) ? 'owned' : held.has(id) || selected.has(id) ? 'selected'
      : { F: 'free', H: 'held', S: 'sold' }[seatState(id)];
    button.className = `seat ${state}`;
    button.disabled = busy || Boolean(mine.hold) || !(state === 'free' || state === 'selected');
    const name = `Seat ${label(id)}, ${money(seatInfo(id).price)}, ${state}`;
    button.title = name;
    button.setAttribute('aria-label', name);
    button.setAttribute('aria-pressed', selected.has(id));
  }
  $('free-count').textContent = seats.split('F').length - 1;
}

function renderPanel() {
  const panel = $('panel');
  const { hold } = mine;
  if (hold?.status === 'PAYING') {
    panel.replaceChildren(el('h2', { textContent: 'Checking your payment' }),
      el('p', { textContent: `We are confirming with the bank. Seats ${hold.seatIds.map(label).join(', ')} stay reserved for you. Do not pay again.` }));
  } else if (hold) {
    const card = el('select', { id: 'card' },
      el('option', { value: 'tok_ok', textContent: 'Card that works' }),
      el('option', { value: 'tok_decline', textContent: 'Card that is declined' }),
      el('option', { value: 'tok_timeout', textContent: 'Bank reply gets lost' }));
    panel.replaceChildren(
      el('h2', { textContent: 'Seats held for you' }),
      el('div', { className: 'timer', id: 'timer' }),
      el('div', { textContent: hold.seatIds.map(label).join(', ') }),
      el('div', { className: 'total' }, 'Total', el('span', { textContent: money(hold.amount) })),
      el('label', {}, 'Test card', card),
      el('button', { textContent: busy ? 'Paying…' : `Pay ${money(hold.amount)}`, disabled: busy, onclick: () => pay(hold.id, card.value) }),
      el('button', { className: 'quiet', textContent: 'Release seats', disabled: busy, onclick: () => release(hold.id) }));
    tick();
  } else {
    const ids = [...selected].sort((a, b) => a - b);
    const total = ids.reduce((sum, id) => sum + seatInfo(id).price, 0);
    panel.replaceChildren(
      el('h2', { textContent: ids.length ? 'Your pick' : 'Pick your seats' }),
      el('div', { textContent: ids.length ? ids.map(label).join(', ') : `Choose up to ${show.maxSeats} seats on the map.` }),
      el('div', { className: 'total' }, 'Total', el('span', { textContent: money(total) })),
      el('button', { textContent: 'Hold these seats', disabled: busy || !ids.length, onclick: holdSeats }));
  }
  $('bookings').replaceChildren(...(mine.bookings.length ? [el('h2', { textContent: 'Your bookings' })] : []),
    ...mine.bookings.map((b) => el('p', { textContent: `${b.seatIds.map(label).join(', ')}: ${money(b.amount)} paid (${b.paymentRef})` })));
}

function render() { renderMap(); renderPanel(); }

function tick() {
  const timer = $('timer');
  if (!timer) return;
  const left = Math.max(0, Math.ceil((deadline - performance.now()) / 1000));
  timer.textContent = `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`;
  timer.classList.toggle('low', left <= 60);
  if (left === 0 && !busy) refreshMine();
}

async function refreshMine() {
  const before = mine.hold;
  mine = await api(`/shows/${SHOW}/mine`);
  if (mine.hold) deadline = performance.now() + mine.hold.expiresInMs;
  if (before && !mine.hold) {
    if (mine.bookings.some((b) => b.id === before.id)) say('Booked. Enjoy the show!');
    else say('Your hold ended and the seats are back on sale. You have not been charged.', true);
  }
  // Redraw the panel only on a real change, so an open card list is not closed.
  if (before?.id !== mine.hold?.id || before?.status !== mine.hold?.status) render();
}

async function refreshSeats() {
  seats = (await api(`/shows/${SHOW}/availability`)).seats;
  const lost = [...selected].filter((id) => seatState(id) !== 'F');
  if (lost.length && !mine.hold && !busy) {
    lost.forEach((id) => selected.delete(id));
    say(`${lost.map(label).join(', ')} just went. Please pick again.`, true);
    renderPanel();
  }
  renderMap();
}

// Runs one user action with the buttons locked, then shows the true server state.
async function act(work) {
  if (busy) return;
  busy = true;
  say();
  render();
  try { await work(); } catch (err) { say(err.message, true); }
  try {
    mine = await api(`/shows/${SHOW}/mine`);
    if (mine.hold) deadline = performance.now() + mine.hold.expiresInMs;
  } catch { /* the poll will catch up */ }
  busy = false;
  render();
}

const holdSeats = () => act(async () => {
  try {
    await api(`/shows/${SHOW}/holds`, 'POST', { seatIds: [...selected] });
    selected.clear();
  } catch (err) {
    err.seatIds?.forEach((id) => selected.delete(id));
    throw err;
  }
});
const pay = (id, token) => act(async () => {
  payKey ??= newKey(); // kept after a lost connection, so a retry cannot charge twice
  let result;
  try {
    result = await api(`/holds/${id}/pay`, 'POST', { token }, { 'Idempotency-Key': payKey });
  } catch (err) {
    if (err.error) payKey = null; // the server answered, so the next click is a new attempt
    throw err;
  }
  payKey = null;
  if (result.status === 'CONFIRMED') say('Booked. Enjoy the show!');
});
const release = (id) => act(() => api(`/holds/${id}`, 'DELETE'));

async function poll() {
  try {
    await refreshSeats();
    if (mine.hold?.status === 'PAYING' && !busy) await refreshMine();
  } catch { /* offline or busy: try again on the next round */ }
  setTimeout(poll, 1500 + Math.random() * 1000); // jitter, so browsers do not poll in step
}

try {
  show = await api(`/shows/${SHOW}`);
  show.seats.forEach((s, i) => index.set(s.id, i));
  buildMap();
  await refreshMine();
  render();
  poll();
  setInterval(tick, 250);
} catch (err) {
  say(`Could not load the show: ${err.message}`, true);
}
