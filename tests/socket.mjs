import { test } from 'node:test';
import assert from 'node:assert/strict';
import { once } from 'node:events';

test('WebSocket handshake, membership and drawing across both routes', { timeout: 8000 }, async t => {
    async function join(path, username) {
        const ws = new WebSocket('ws://127.0.0.1:8080' + path);
        t.after(() => ws.close());
        await once(ws, 'open');
        const ready = new Promise(resolve => {
            ws.onmessage = event => {
                const {path, data} = JSON.parse(event.data);
                if (path === 'user/add' && data.isMe) resolve(data.username);
            };
        });
        ws.send(JSON.stringify({path: 'user/login', data: {username}}));
        assert.equal(await ready, username);
        return ws;
    }

    const alice = await join('/paintroom', 'Alice');
    const bob = await join('/wss2/paintroom', 'Bob');
    const data = {type: 'pencil', positionStart: {x: 1, y: 2}, positionEnd: {x: 3, y: 4}};
    const received = once(bob, 'message');
    alice.send(JSON.stringify({path: 'paint', data}));
    assert.deepEqual(JSON.parse((await received)[0].data), {path: 'paint', data: {...data, username: 'Alice'}});
    const left = once(alice, 'message');
    bob.close();
    assert.deepEqual(JSON.parse((await left)[0].data), {path: 'user/remove', data: {username: 'Bob'}});
});
