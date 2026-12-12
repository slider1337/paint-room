import { test } from 'node:test';
import assert from 'node:assert/strict';
import { once } from 'node:events';
import { execFileSync } from 'node:child_process';

const containers = process.env.PAINT_CONTAINER_TEST === '1';

function serviceHost(service) {
    if (!containers) return '127.0.0.1';
    const id = execFileSync('docker', ['compose', 'ps', '-q', service], {encoding: 'utf8'}).trim();
    return execFileSync('docker', ['inspect', '-f',
        '{{(index .NetworkSettings.Networks "paint-room_room").IPAddress}}', id], {encoding: 'utf8'}).trim();
}

test('ordered replay on join, both routes, and revocation on an open connection', {timeout: containers ? 90000 : 10000}, async t => {
    const sessions = new Map();
    async function join(path, username, id) {
        const php = ['php', '-r', String.raw`
            require 'vendor/autoload.php';
            echo (new PaintRoom\Server\Storage(getenv('PAINT_DB') ?: '/data/paint.sqlite'))->signIn((int)$argv[1], $argv[2]);
        `, String(id), username];
        const [binary, ...args] = containers ? ['docker', 'compose', 'exec', '-T', 'worker', ...php] : php;
        const token = execFileSync(binary, args, {encoding: 'utf8'});
        const cookie = '__Host-paint-session=' + token;
        sessions.set(username, cookie);
        const ws = new WebSocket('ws://' + serviceHost('worker') + ':8080' + path, {headers: {Cookie: cookie}});
        t.after(() => ws.close());
        // One FIFO for replay and live frames, including messages arriving before the next await.
        const frames = [];
        let wake;
        ws.onmessage = event => { frames.push(JSON.parse(event.data)); wake?.(); };
        async function next() {
            if (!frames.length) await new Promise(resolve => { wake = resolve; });
            return frames.shift();
        }
        await once(ws, 'open');
        ws.send(JSON.stringify({path: 'user/login', data: {username: 'forged'}}));
        assert.deepEqual(await next(), {path: 'user/login', data: {username}});
        return {ws, next};
    }
    const alice = await join('/paintroom', 'Alice', 1);
    assert.equal((await alice.next()).path, 'user/add');
    const stroke = x => ({path: 'paint', data: {type: 'pencil', positionStart: {x, y: 2}, positionEnd: {x: 3, y: 4}}});
    alice.ws.send(JSON.stringify(stroke(1)));
    assert.equal((await alice.next()).data.username, 'Alice');
    const joining = join('/wss2/paintroom', 'Bob', 2);
    alice.ws.send(JSON.stringify(stroke(2)));
    const bob = await joining;
    alice.ws.send(JSON.stringify(stroke(3)));
    const seen = [];
    while (seen.length < 3) {
        const frame = await bob.next();
        if (frame.path === 'paint') seen.push(frame.data.positionStart.x);
    }
    assert.deepEqual(seen, [1, 2, 3]);
    const logout = await fetch('http://' + serviceHost('auth') + ':8081/auth/logout', {
        method: 'POST', headers: {Cookie: sessions.get('Bob'), Origin: 'https://paint-room.de'},
    });
    assert.equal(logout.status, 204);
    const closed = once(bob.ws, 'close');
    bob.ws.send(JSON.stringify({path: 'paint/clear'}));
    await closed;
    if (containers) {
        execFileSync('docker', ['compose', 'up', '-d', '--no-deps', '--force-recreate', '--wait', 'worker']);
    }
    const carol = await join('/rooms/main/socket', 'Carol', 3);
    for (const x of seen) assert.equal((await carol.next()).data.positionStart.x, x);
});

test('private room invitation, live spectator and independent canvas', {timeout: 30000}, async t => {
    const worker = 'ws://' + serviceHost('worker') + ':8080';
    function cookie(name, id) {
        const php = ['php', '-r', String.raw`
            require 'vendor/autoload.php';
            echo (new PaintRoom\Server\Storage(getenv('PAINT_DB') ?: '/data/paint.sqlite'))->signIn((int)$argv[1], $argv[2]);
        `, String(id), name];
        const [bin, ...args] = containers ? ['docker', 'compose', 'exec', '-T', 'worker', ...php] : php;
        return '__Host-paint-session=' + execFileSync(bin, args, {encoding: 'utf8'});
    }
    async function join(room, session) {
        const ws = new WebSocket(worker + '/rooms/' + room + '/socket', {headers: {Cookie: session}});
        t.after(() => ws.close());
        const queue = [];
        let wake;
        ws.onmessage = event => { queue.push(JSON.parse(event.data)); wake?.(); };
        async function take(path) {
            for (;;) {
                if (!queue.length) await new Promise(resolve => { wake = resolve; });
                const frame = queue.shift();
                if (frame.path === path) return frame.data;
            }
        }
        const send = (path, data) => ws.send(JSON.stringify({path, data}));
        await once(ws, 'open');
        send('user/login');
        await take('user/login');
        return {send, take, queue};
    }
    const owner = cookie('Owner', 11);
    const viewer = cookie('Spectator', 12);
    const lobby = await join('main', owner);
    lobby.send('room/create', {title: 'Private studio', public: false});
    const {id} = await lobby.take('room/open');
    const denied = new WebSocket(worker + '/rooms/' + id + '/socket', {headers: {Cookie: viewer}});
    await once(denied, 'error');
    const studio = await join(id, owner);
    studio.send('room/invite', {role: 'viewer'});
    const invitation = await studio.take('room/invite');
    const other = await join('main', viewer);
    other.send('room/redeem', invitation);
    assert.equal((await other.take('room/open')).id, id);
    const spectator = await join(id, viewer);
    const stroke = {type: 'brush', positionStart: {x: 4, y: 0}, positionEnd: {x: 8, y: 1}};
    spectator.send('paint', stroke);
    spectator.send('paint/clear');
    spectator.send('room/state');
    assert.equal((await spectator.take('room/state')).role, 'viewer');
    studio.send('paint', stroke);
    const live = await spectator.take('paint');
    assert.equal(live.username, 'Owner');
    assert.equal(live.type, 'brush');
    assert.match(live.color, /^#[a-f0-9]{6}$/);
    const late = await join(id, viewer);
    assert.deepEqual(await late.take('paint'), live);
    studio.send('room/snapshot-save');
    const {selected} = await studio.take('room/snapshots');
    studio.send('room/snapshot-fork',{id:selected,name:'Privater Ableger',visibility:0});
    const fork = await join((await studio.take('room/open')).id,owner);
    assert.deepEqual(await fork.take('paint'),live);
    studio.send('paint/clear',{backup:true});
    await spectator.take('paint/clear');
    studio.send('room/snapshot-restore',{id:selected});
    await spectator.take('paint/clear');
    assert.deepEqual(await spectator.take('paint'),live);
    fork.send('room/state');
    await fork.take('room/state');
    fork.send('paint',{...stroke,positionEnd:{x:22,y:33}});
    assert.deepEqual((await fork.take('paint')).positionEnd,{x:22,y:33});
    const original = await join(id,owner);
    assert.deepEqual(await original.take('paint'),live);
    original.send('room/state');
    while (!original.queue.some(frame=>frame.path==='room/state')) await new Promise(resolve=>setTimeout(resolve,5));
    assert.ok(!original.queue.some(frame=>frame.path==='paint'));
    other.send('room/state');
    // Inspect the other connection through a same-worker ordering barrier.
    while (!other.queue.some(frame => frame.path === 'room/state')) {
        await new Promise(resolve => setTimeout(resolve, 5));
    }
    assert.ok(!other.queue.some(frame => frame.path === 'paint' && frame.data.username === 'Owner'));
});

test('anonymous live socket replays the public room and reports its audience', {timeout: 10000}, async t => {
    const ws = new WebSocket('ws://' + serviceHost('worker') + ':8080/live/main/socket');
    t.after(() => ws.close());
    const received = new Promise((resolve, reject) => {
        ws.onerror = reject;
        ws.onmessage = ({data}) => {
            const frame = JSON.parse(data);
            if (frame.path === 'live/presence') resolve(frame.data);
        };
    });
    await once(ws,'open');
    ws.send('watch');
    assert.ok((await received).viewers >= 1);
});
