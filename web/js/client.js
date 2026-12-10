const form = document.querySelector('form');
const room = document.querySelector('main');
const users = document.querySelector('ul');
const canvas = document.querySelector('canvas');
const ctx = canvas.getContext('2d');
const status = form.querySelector('output');
const submit = form.querySelector('button');
const endpoint = new URL('/rooms/main/socket', location.href);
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
    redraw.textContent = 'Redraw';
}

function finishReplay() {
    stopReplay();
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    picture.forEach(draw);
}

function draw({positionStart: start, positionEnd: end}) {
    ctx.beginPath();
    ctx.strokeStyle = 'blue';
    ctx.lineWidth = 5;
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
        case 'text':
            status.value = data.text;
            submit.disabled = false;
            break;
        case 'user/login':
            clear();
            users.replaceChildren();
            form.hidden = true;
            room.hidden = false;
            break;
        case 'user/add': {
            const item = document.createElement('li');
            item.id = 'member-' + data.username;
            item.textContent = data.username + (data.isMe ? ' (Me)' : '');
            users.append(item);
            break;
        }
        case 'user/remove':
            document.getElementById('member-' + data.username)?.remove();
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
            submit.textContent = 'Sign in with GitHub';
            form.action = '/auth/login';
            form.onsubmit = null;
            submit.disabled = false;
            return;
        }
        submit.textContent = 'Rejoin as ' + account.name;
        form.onsubmit = event => { event.preventDefault(); enterRoom(); };
        socket = new WebSocket(endpoint);
        socket.onopen = () => socket.send(JSON.stringify({path: 'user/login'}));
        socket.onmessage = event => receive(JSON.parse(event.data));
        socket.onclose = () => {
            stopReplay();
            room.hidden = true;
            form.hidden = false;
            submit.disabled = false;
            status.value = 'Connection closed. Please rejoin the room.';
        };
    } catch {
        status.value = 'Unable to connect. Please try again.';
        submit.textContent = 'Retry';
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
        window.alert('Sign out failed. Please try again.');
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
    if (!event.isPrimary || event.button !== 0) return;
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
    const stroke = {type: 'pencil', positionStart: previous, positionEnd: point(event)};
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
    redraw.textContent = 'Skip replay';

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

document.querySelector('#clear').onclick = () => {
    if (confirm('Do you really want to delete the picture?') && socket.readyState === WebSocket.OPEN) {
        socket.send(JSON.stringify({path: 'paint/clear'}));
    }
};
