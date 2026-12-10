const form = document.querySelector('#paint-room-login');
const room = document.querySelector('main');
const users = document.querySelector('ul');
const canvas = document.querySelector('canvas');
const ctx = canvas.getContext('2d');
const status = form.querySelector('output');
const submit = form.querySelector('button');
const element = id => document.getElementById(id);
const query = new URLSearchParams(location.search);
const invite = location.hash.startsWith('#invite=') ? location.hash.slice(8) : '';
if (invite) sessionStorage.setItem('invitation', invite);
const roomId = sessionStorage.getItem('invitation') ? 'main' : query.get('room') || 'main';
const endpoint = new URL('/rooms/' + encodeURIComponent(roomId) + '/socket', location.href);
let accountId;
let canDraw = false;
function send(path, data) {
    if (socket?.readyState === WebSocket.OPEN) socket.send(JSON.stringify({path, data}));
}
const colorNames = new Map();
const copy = await fetch('/design/texte-de.json').then(response => response.json());
const tokens = getComputedStyle(document.documentElement);
for (const [key, name] of Object.entries(copy.farben)) {
    const hex = tokens.getPropertyValue('--pr-c-' + key).trim().toLowerCase();
    colorNames.set(hex, name);
}

function swatch(color, selected = false) {
    const chip = document.createElement('span');
    chip.className = selected ? 'swatch selected' : 'swatch';
    chip.style.setProperty('--member-color', color);
    const name = colorNames.get(color.toLowerCase()) ?? color;
    chip.title = name;
    chip.setAttribute('role', 'img');
    chip.setAttribute('aria-label', selected ? name + ' (aktuell)' : name);
    if (name === 'Sonnengelb' || name === 'Ocker') chip.style.setProperty('--check-color', 'var(--pr-ink)');
    return chip;
}

function colorChoice(color, current) {
    const label = document.createElement('label');
    label.className = 'swatch-choice';
    const radio = document.createElement('input');
    radio.type = 'radio';
    radio.name = 'drawing-color';
    radio.value = color;
    radio.checked = color === current;
    const chip = swatch(color);
    chip.setAttribute('aria-hidden', 'true');
    label.append(radio, chip, chip.title);
    return label;
}

let toastTimer;
function notify(message) {
    const output = element('feedback');
    output.value = message;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { output.value = ''; }, 6000);
}

function updateRoom({role, rules, palettes}) {
    canDraw = role !== 'viewer' && (rules.pencil || rules.brush);
    const tool = element('tool');
    const selected = tool.value;
    tool.replaceChildren(...['pencil','brush'].filter(key => rules[key]).map(key => new Option(key === 'pencil' ? 'Stift' : 'Pinsel', key)));
    if (rules[selected]) tool.value = selected;
    tool.disabled = !canDraw;
    element('clear').hidden = element('settings').hidden = role !== 'admin';
    for (const key of ['pencil','brush','change','exclusive']) element(key).checked = rules[key];
    element('size').value = rules.size;
    const me = palettes.find(person => person.account === accountId);
    if (!me) return;
    element('color').value = me.color;
    element('color').disabled = !canDraw || !rules.change || rules.size > 0;
    const palette = element('palette');
    palette.hidden = rules.size === 0;
    palette.disabled = !canDraw || !rules.change;
    element('free-color').hidden = !palette.hidden;
    const group = palette.querySelector('.swatches');
    const focused = group.contains(document.activeElement) ? document.activeElement.value : null;
    group.replaceChildren(...JSON.parse(me.palette).map(color => colorChoice(color, me.color)));
    if (focused) Array.from(group.querySelectorAll('input')).find(input => input.value === focused)?.focus();
    for (const person of palettes) {
        const avatar = element('member-' + person.account)?.querySelector('.avatar');
        avatar?.style.setProperty('--member-color', person.color);
    }
    element('assigned').hidden = rules.size === 0;
    element('assigned').querySelector('div').replaceChildren(...palettes.map(person => {
        const row = document.createElement('p');
        row.className = 'person-colors';
        const current = colorNames.get(person.color.toLowerCase()) ?? person.color;
        row.append(person.name + ' · ' + current);
        for (const color of JSON.parse(person.palette)) row.append(swatch(color, color === person.color));
        return row;
    }));
}
endpoint.protocol = location.protocol === 'https:' ? 'wss:' : 'ws:';

let socket;
let previous;
const picture = [];
const redraw = document.querySelector('#redraw');
let replayFrame = null;
redraw.disabled = true;

function appendStroke(stroke) {
    picture.push(stroke);
    redraw.disabled = false;
    if (replayFrame === null) draw(stroke);
}

function stopReplay() {
    if (replayFrame !== null) cancelAnimationFrame(replayFrame);
    replayFrame = null;
    redraw.textContent = 'Erneut abspielen';
}

function finishReplay() {
    stopReplay();
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    picture.forEach(draw);
}

function draw({positionStart: start, positionEnd: end, type, color}) {
    ctx.beginPath();
    ctx.strokeStyle = color || 'blue';
    ctx.lineWidth = type === 'brush' ? 14 : 5;
    ctx.lineCap = 'round';
    ctx.moveTo(start.x, start.y);
    ctx.lineTo(end.x, end.y);
    ctx.stroke();
}

function clear() {
    stopReplay();
    redraw.disabled = true;
    previous = null;
    picture.length = 0;
    ctx.clearRect(0, 0, canvas.width, canvas.height);
}

function receive({path, data}) {
    switch (path) {
        case 'room/state':
            updateRoom(data);
            break;
        case 'room/refresh':
            send('room/state');
            break;
        case 'room/open':
            location.assign('/?room=' + encodeURIComponent(data.id));
            break;
        case 'room/invite':
            element('link').hidden = false;
            element('link').value = location.origin + '/#invite=' + data.token;
            element('link').select();
            break;
        case 'room/list':
            element('rooms').replaceChildren(...data.rooms.map(r => new Option(r.title, r.id)));
            element('rooms').value = roomId;
            break;
        case 'text':
            notify(data.text);
            status.value = data.text;
            submit.disabled = false;
            break;
        case 'user/login':
            const invitation = sessionStorage.getItem('invitation');
            if (invitation) {
                sessionStorage.removeItem('invitation');
                history.replaceState(null, '', '/');
                send('room/redeem', {token: invitation});
            }
            send('room/list');
            send('room/state');
            clear();
            users.replaceChildren();
            form.hidden = true;
            room.hidden = false;
            break;
        case 'user/add': {
            const item = document.createElement('li');
            item.id = 'member-' + data.account;
            const avatar = document.createElement('span');
            avatar.className = 'avatar';
            avatar.setAttribute('aria-hidden', 'true');
            avatar.textContent = data.username.trim().split(/\s+/u).slice(0, 2).map(word => Array.from(word)[0]).join('').toLocaleUpperCase('de');
            item.append(avatar, data.username);
            if (data.isMe) {
                const badge = document.createElement('span');
                badge.className = 'pill';
                badge.textContent = 'Du';
                item.append(badge);
            }
            users.append(item);
            send('room/state');
            break;
        }
        case 'user/remove':
            document.getElementById('member-' + data.account)?.remove();
            break;
        case 'paint':
            appendStroke(data);
            break;
        case 'paint/clear':
            clear();
            break;
    }
}

async function enterRoom() {
    submit.disabled = true;
    try {
        const response = await fetch('/auth/session', {cache: 'no-store'});
        if (!response.ok) throw new Error();
        const account = await response.json();
        if (!account) {
            const providers = await fetch('/auth/providers', {cache: 'no-store'});
            if (!providers.ok) throw new Error();
            const labels = {google: 'Google', facebook: 'Facebook', github: 'GitHub'};
            const enabled = await providers.json();
            const links = Object.entries(labels).filter(([id]) => enabled.includes(id)).map(([id, label]) => {
                const link = document.createElement('a');
                link.href = id === 'github' ? '/auth/login' : '/auth/login/' + id;
                link.className = 'button';
                link.textContent = copy.auth[id] ?? 'Weiter mit ' + label;
                return link;
            });
            element('providers').replaceChildren(...links);
            element('providers').hidden = false;
            submit.hidden = true;
            status.value = links.length ? '' : 'Die Anmeldung wird noch eingerichtet.';
            return;
        }
        accountId = account.id;
        submit.textContent = 'Erneut beitreten als ' + account.name;
        form.onsubmit = event => { event.preventDefault(); enterRoom(); };
        socket = new WebSocket(endpoint);
        socket.onopen = () => socket.send(JSON.stringify({path: 'user/login'}));
        socket.onmessage = event => receive(JSON.parse(event.data));
        socket.onclose = () => {
            stopReplay();
            room.hidden = true;
            form.hidden = false;
            submit.disabled = false;
            status.value = 'Die Verbindung wurde getrennt. Tritt dem Raum erneut bei.';
        };
    } catch {
        status.value = 'Verbindung fehlgeschlagen. Versuch es erneut.';
        submit.textContent = 'Erneut versuchen';
        submit.disabled = false;
        form.onsubmit = event => { event.preventDefault(); enterRoom(); };
    }
}

document.querySelector('#logout').onclick = async () => {
    try {
        const response = await fetch('/auth/logout', {method: 'POST'});
        if (!response.ok) throw new Error();
        location.replace('/');
    } catch {
        notify('Abmelden fehlgeschlagen. Versuch es erneut.');
    }
};
enterRoom();

function point(event) {
    const rect = canvas.getBoundingClientRect();
    return {
        x: (event.clientX - rect.left) * canvas.width / rect.width,
        y: (event.clientY - rect.top) * canvas.height / rect.height,
    };
}

canvas.onpointerdown = event => {
    if (!canDraw || !event.isPrimary || event.button !== 0) return;
    if (replayFrame !== null) finishReplay();
    canvas.setPointerCapture(event.pointerId);
    previous = point(event);
};
canvas.onlostpointercapture = event => {
    if (event.isPrimary) previous = null;
};
canvas.onpointermove = event => {
    if (!previous || !event.isPrimary || !canvas.hasPointerCapture(event.pointerId)
        || socket.readyState !== WebSocket.OPEN) return;
    const stroke = {type: element('tool').value, color: element('color').value, positionStart: previous, positionEnd: point(event)};
    socket.send(JSON.stringify({path: 'paint', data: stroke}));
    previous = stroke.positionEnd;
};

redraw.onclick = () => {
    if (replayFrame !== null) {
        finishReplay();
        return;
    }
    previous = null;
    const count = picture.length;
    const duration = Math.min(8000, Math.max(800, count * 12));
    let start;
    let index = 0;
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    redraw.textContent = 'Wiedergabe überspringen';

    function frame(now) {
        start ??= now;
        const progress = Math.min(1, (now - start) / duration);
        // Keep the original duration even when other people draw during replay.
        const end = progress === 1 ? picture.length : Math.floor(progress * count);
        while (index < end) draw(picture[index++]);
        if (progress === 1) stopReplay();
        else replayFrame = requestAnimationFrame(frame);
    }
    replayFrame = requestAnimationFrame(frame);
};

const clearDialog = element('clear-dialog');
element('clear').onclick = () => {
    clearDialog.returnValue = '';
    clearDialog.showModal();
};
clearDialog.addEventListener('close', () => {
    if (clearDialog.returnValue === 'clear' && !element('clear').hidden) send('paint/clear');
});

element('rooms').onchange = event => location.assign('/?room=' + encodeURIComponent(event.target.value));
element('rooms').onfocus = () => send('room/list');
element('create').onclick = () => send('room/create', {title: element('title').value, public: element('public').checked});
element('invite').onclick = () => send('room/invite', {role: document.querySelector('[name=invite-role]:checked').value});
for (const key of ['color','palette']) element(key).onchange = event => {
    send('room/color', {color: event.target.value});
    send('room/state');
};
element('save').onclick = () => {
    const rules = {size: Number(element('size').value)};
    for (const key of ['pencil','brush','change','exclusive']) rules[key] = element(key).checked;
    send('room/settings', rules);
};
