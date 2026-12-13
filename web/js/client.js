import {management} from './management.js';
import {afterLogin,emailEntry,overview} from './entry.js';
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
const live = /^\/live\/(main|[a-f0-9]{24})$/.test(location.pathname);
let visibility=0;
let shareToken='';
let watchers=0;
let accountId;
let canDraw = false;
function send(path, data) {
    if (socket?.readyState === WebSocket.OPEN) socket.send(JSON.stringify({path, data}));
}
const manage=management(roomId,send);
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

const mobile = matchMedia('(max-width:599px)');
const tools = {pencil:'tool-pen', eraser:'tool-erase', line:'tool-line', shape:'tool-shape', brush:'tool-brush', fill:'tool-fill', text:'tool-text'};
let activeTool = 'pencil';
let previousTool = 'eraser';
let restoredAccount;
const shapePicker = element('shape-picker');
function selectedShape() { return shapePicker.querySelector(':checked'); }
shapePicker.onchange = () => updateToolStatus();
let width = 8;
let eraserWidth = 68;
function toolWidth() { return activeTool === 'eraser' ? eraserWidth : width; }
let currentColor;
let state;
let saved = 0;
let replaying = true;
let replacingPicture = false;
const online = new Map();
const cursors = new Map();
let picture = [];
let transfer;
let animation;
const pending = [];
let socket;
let zoom = 1;
let pan = {x:0,y:0};
const touches = new Map();
let gesture;
let pinch;
let lastCursor = 0;
endpoint.protocol = location.protocol === 'https:' ? 'wss:' : 'ws:';

function avatar(person) {
    const node = document.createElement('span');
    node.className = 'avatar';
    node.style.setProperty('--member-color',person.color);
    node.textContent = person.name.trim().split(/\s+/u).slice(0,2).map(word => Array.from(word)[0]).join('').toUpperCase();
    return node;
}

function presence() {
    if (!state) return;
    const people = state.palettes.filter(p => online.has(p.account));
    const artists = people.filter(p => p.role !== 'viewer');
    const viewers = watchers + people.length - artists.length;
    element('avatars').replaceChildren(...artists.slice(0,4).map(avatar));
    element('count').textContent = artists.length + ' zeichnen';
    element('viewer-count').textContent = viewers + ' schauen zu';
    element('meta').textContent = viewers + ' schauen live zu' + (saved ? ' · automatisch gespeichert vor ' + Math.floor((Date.now()-saved)/1000) + ' s' : '');
    users.replaceChildren(...artists.map(person => {
        const row = document.createElement('li');
        row.append(avatar(person), person.name + (person.account === accountId ? ' (Du)' : ''));
        const badge = document.createElement('span');
        badge.className = 'pill';
        badge.textContent = person.role === 'admin' ? 'Raumadmin' : 'Zeichner';
        row.append(badge, cursors.has(person.account) ? 'zeichnet gerade' : 'bereit');
        for (const color of JSON.parse(person.palette)) row.append(swatch(color,color === person.color));
        row.append(colorNames.get(person.color) ?? '');
        return row;
    }));
}

function preview() {
    document.body.style.setProperty('--ink',currentColor);
    document.body.style.setProperty('--dot',Math.min(14,Math.max(4,toolWidth()*.7))+'px');
    element('ink-name').textContent = (colorNames.get(currentColor) ?? '')+' · '+toolWidth()+' px';
    const sample = document.querySelector('.sample path');
    sample.setAttribute('stroke',currentColor);
    sample.setAttribute('stroke-width',toolWidth());
    updateToolStatus();
}

function selectTool(tool, toggle = false) {
    const same = activeTool === tool;
    if (!same) previousTool = activeTool;
    activeTool = tool;
    shapePicker.hidden = tool !== 'shape';
    element('width-title').textContent = tool === 'eraser' ? 'Radierdurchmesser' : 'Strichstärke';
    for (const radio of element('widths').querySelectorAll('input')) {
        radio.parentElement.hidden = radio.value === '68' && tool !== 'eraser';
        radio.checked = Number(radio.value) === toolWidth();
    }
    if (currentColor) preview();
    if (!same && accountId != null) {
        try { localStorage.setItem('paint-tools-'+accountId, JSON.stringify([activeTool,previousTool])); } catch {}
        element('tool-announcement').textContent = element(tools[tool]).title+' aktiv';
    }
    for (const [key,id] of Object.entries(tools)) {
        element(id).setAttribute('aria-pressed',String(tool === key));
    }
    element('pen-title').textContent = element(tools[tool]).title;
    renderToolControls();
    if (toggle && tool !== 'eraser') element('pen').togglePopover(!same || !element('pen').matches(':popover-open'));
}

function updateRoom(data) {
    state = data;
    manage.state(data.role,visibility);
    watchers=data.watchers ?? 0;
    const {role,rules,palettes} = state;
    canDraw = !transfer && role !== 'viewer';
    element('manual-redraw').hidden=role!=='admin';
    for (const [key,id] of Object.entries(tools)) {
        element(id).hidden = rules[key] === false;
        element(id).disabled = !canDraw;
    }
    element('toolbar').hidden = !canDraw;
    for (const id of ['clear','settings-open']) element(id).hidden = role !== 'admin';
    for (const key of ['pencil','brush','change','exclusive','line','shape','eraser','fill','text']) element(key).checked = rules[key] ?? true;
    element('color-mode').value=rules.size?'fixed':'free';
    element('size-label').hidden=!rules.size;
    element('size').value = rules.size || 3;
    element('size').max = rules.exclusive ? 3 : 6;
    if (restoredAccount !== accountId) {
        restoredAccount = accountId;
        try {
            const pair = JSON.parse(localStorage.getItem('paint-tools-'+accountId));
            if (Array.isArray(pair) && pair.length === 2 && pair[0] !== pair[1] && pair.every(id => Object.hasOwn(tools,id))) {
                [activeTool,previousTool] = pair;
            }
        } catch {}
    }
    const allowed = Object.keys(tools).filter(tool => rules[tool] !== false);
    if (!allowed.includes(activeTool)) activeTool = allowed.includes(previousTool) ? previousTool : allowed[0] ?? 'pencil';
    if (previousTool === activeTool || !allowed.includes(previousTool)) previousTool = allowed.find(tool => tool !== activeTool);
    selectTool(activeTool);
    element('mobile-redo').disabled = !data.canRedo;
    if (!canDraw) closeToolPanels();
    element('invite-open').hidden=role==='viewer';
    setInvitation();
    const me = palettes.find(p => p.account === accountId);
    if (me && canDraw) {
        currentColor = me.color.toLowerCase();
        const occupied = palettes.filter(p => p.account !== accountId && p.role !== 'viewer').map(p => p.color);
        const colors = rules.size ? JSON.parse(me.palette) : [...colorNames.keys()].filter(c => !rules.exclusive || c === currentColor || !occupied.includes(c));
        const group = element('palette').querySelector('.swatches');
        const focused = group.contains(document.activeElement) && document.activeElement.value;
        group.replaceChildren(...colors.map(color => colorChoice(color,currentColor)));
        if (focused) [...group.querySelectorAll('input')].find(input => input.value === focused)?.focus();
        element('palette').disabled = !rules.change;
        element('assigned').querySelector('div').replaceChildren(...palettes.filter(p => p.account !== accountId && p.role !== 'viewer').map(p => {
            const row = document.createElement('p');
            row.className = 'person-colors';
            row.append(p.name, ...JSON.parse(p.palette).map(c => swatch(c,c === p.color)));
            return row;
        }));
        element('rule').textContent = rules.size ? rules.size+' feste Farben pro Person' : 'Farben frei wechselbar';
        preview();
    }
    const assigned = palettes.flatMap(p => JSON.parse(p.palette));
    element('sharing').textContent = rules.exclusive && new Set(assigned).size < assigned.length ? 'Farben werden geteilt' : '';
    presence();
    placeCursors();
}

function segments(stroke) {
    const a=stroke.positionStart, b=stroke.positionEnd;
    if (stroke.type !== 'shape') return [[a,b]];
    const cx=(a.x+b.x)/2, cy=(a.y+b.y)/2;
    let points;
    if (stroke.shape === 'triangle') {
        points = [{x:cx,y:Math.min(a.y,b.y)}, {x:b.x,y:Math.max(a.y,b.y)}, {x:a.x,y:Math.max(a.y,b.y)}];
    } else if (stroke.shape === 'ellipse' || stroke.shape === 'circle') {
        let rx=Math.abs(a.x-b.x)/2, ry=Math.abs(a.y-b.y)/2;
        if (stroke.shape === 'circle') rx=ry=Math.min(rx,ry);
        points = Array.from({length:64}, (_,i) => {
            const angle=i*Math.PI/32;
            return {x:cx+rx*Math.cos(angle),y:cy+ry*Math.sin(angle)};
        });
    } else {
        points = [a,{x:b.x,y:a.y},b,{x:a.x,y:b.y}];
    }
    return points.map((point,i) => [point,points[(i+1)%points.length]]);
}

function distance(p,a,b) {
    const dx=b.x-a.x, dy=b.y-a.y;
    const t=Math.max(0,Math.min(1,((p.x-a.x)*dx+(p.y-a.y)*dy)/(dx*dx+dy*dy || 1)));
    return Math.hypot(p.x-a.x-t*dx,p.y-a.y-t*dy);
}

function touchesStroke(eraser,stroke) {
    const [a,b]=segments(eraser)[0];
    const drawnWidth = stroke.type === 'brush' ? stroke.width*2 : stroke.width;
    const radius=(eraser.width+drawnWidth)/2;
    const side=(p,q,r)=>(q.x-p.x)*(r.y-p.y)-(q.y-p.y)*(r.x-p.x);
    return segments(stroke).some(([p,q]) =>
        (side(a,b,p)*side(a,b,q)<0 && side(p,q,a)*side(p,q,b)<0)
        || Math.min(distance(a,p,q),distance(b,p,q),distance(p,a,b),distance(q,a,b)) <= radius);
}

// Four-connected bucket fill. Mark pixels when queued so each pixel is visited once.
function fillRegion(stroke) {
    const {width:w,height:h}=canvas;
    const x=Math.floor(stroke.positionStart.x), y=Math.floor(stroke.positionStart.y);
    if (x<0 || x>=w || y<0 || y>=h) return;
    const image=ctx.getImageData(0,0,w,h);
    const pixels=new Uint32Array(image.data.buffer);
    const rgb=parseInt(stroke.color.slice(1),16);
    const replacement=new Uint32Array(Uint8Array.of(rgb>>16,(rgb>>8)&255,rgb&255,255).buffer)[0];
    const start=y*w+x, target=pixels[start];
    if (target===replacement) return;
    const queue=new Int32Array(w*h);
    let read=0,write=0;
    function add(i) {
        if (pixels[i]===target) {pixels[i]=replacement;queue[write++]=i;}
    }
    add(start);
    while (read<write) {
        const i=queue[read++],col=i%w;
        if (col>0) add(i-1);
        if (col<w-1) add(i+1);
        if (i>=w) add(i-w);
        if (i<w*(h-1)) add(i+w);
    }
    ctx.putImageData(image,0,0);
}

function draw(stroke) {
    const legacy = !stroke.gesture;
    ctx.strokeStyle = ctx.fillStyle = stroke.color;
    ctx.lineWidth = legacy ? (stroke.type === 'brush' ? 28 : 10) : stroke.width;
    if (stroke.type==='fill') {fillRegion(stroke);return;}
    if (stroke.type==='text') {
        ctx.font=Math.max(14,stroke.width*4)+'px sans-serif';
        ctx.textBaseline='top';
        ctx.fillText(stroke.text,stroke.positionStart.x,stroke.positionStart.y);
        return;
    }
    if (stroke.type==='brush' && !legacy) ctx.lineWidth*=2;
    ctx.lineCap = 'round';
    const factor = legacy ? 2 : 1;
    for (const [a,b] of segments(stroke)) {
        ctx.beginPath();
        if (a.x === b.x && a.y === b.y) {
            ctx.arc(a.x*factor,a.y*factor,ctx.lineWidth/2,0,Math.PI*2);
            ctx.fill();
        } else {
            ctx.moveTo(a.x*factor,a.y*factor);
            ctx.lineTo(b.x*factor,b.y*factor);
            ctx.stroke();
        }
    }
}

function visibleStrokes(strokes) {
    const visible=[];
    for (const stroke of strokes) {
        if (stroke.type !== 'eraser') { visible.push(stroke); continue; }
        const erased = new Set(visible.filter(s => s.account === stroke.account && touchesStroke(stroke,s)).map(s=>s.gesture));
        for (let i=visible.length-1;i>=0;i--) if (visible[i].account===stroke.account && erased.has(visible[i].gesture)) visible.splice(i,1);
    }
    return visible;
}

function repaint() {
    const strokes=picture.concat(pending);
    if (gesture?.preview) strokes.push(gesture.preview);
    ctx.clearRect(0,0,canvas.width,canvas.height);
    visibleStrokes(strokes).forEach(draw);
}

function stopAnimation() {
    if (animation===undefined) return;
    cancelAnimationFrame(animation);
    animation=undefined;
    repaint();
}

function animatePicture() {
    stopAnimation();
    const strokes=visibleStrokes(picture);
    if (!strokes.length) return;
    ctx.clearRect(0,0,canvas.width,canvas.height);
    const start=performance.now();
    let index=0;
    function advance(now) {
        const end=Math.min(strokes.length,Math.ceil(strokes.length*(now-start)/1800));
        while (index<end) draw(strokes[index++]);
        if (index<strokes.length) animation=requestAnimationFrame(advance);
        else {animation=undefined;repaint();}
    }
    animation=requestAnimationFrame(advance);
}

function acceptPart(data) {
    if (!transfer || transfer.version!==data.version) return;
    for (const raw of data.frames) transfer.frames.push(JSON.parse(raw).data);
    if (!data.done) {
        if (live) socket.send('next:'+data.version);
        else send('paint/next',data.version);
        return;
    }
    let frames=transfer.frames;
    for (const event of transfer.events) {
        if (event.path==='paint') frames.push(event.data);
        else if (event.path==='paint/clear') frames=[];
        else frames=frames.filter(s=>s.account!==event.data.account || s.gesture!==event.data.gesture);
    }
    transfer=null;
    picture=frames;
    if (!live && state) { updateRoom(state); send('room/state'); }
    repaint();
    connected();
}

function receive({path,data}) {
    if (['paint/sync','paint/rejected','paint/clear'].includes(path)) element('eraser-ring').setAttribute('hidden','');
    if (path.startsWith('paint/')) stopAnimation();
    if (transfer && ['paint','paint/undo','paint/clear'].includes(path)) {
        transfer.events.push({path,data});
        return;
    }
    switch (path) {
    case 'live/title': replacingPicture=false;element('room-name').textContent=data.title; break;
    case 'live/count': watchers=data.watchers; presence(); break;
    case 'live/presence':
        online.clear();
        data.artists.forEach(p=>online.set(p.account,p.name));
        watchers=data.viewers;
        state={palettes:data.artists}; presence(); break;
    case 'room/state': if (!transfer) connected();replaying=false; updateRoom(data); break;
    case 'access/lost': location.replace('/'); break;
    case 'room/admin': manage.members(data.members); break;
    case 'room/snapshots': manage.entries(data); break;
    case 'room/refresh': send('room/list');send('room/state'); break;
    case 'room/open': if (data.fromSnapshot) sessionStorage.setItem('snapshot-created',data.id); location.assign('/?room='+encodeURIComponent(data.id)); break;
    case 'room/invite':
        shareToken=data.token;setInvitation();
        break;
    case 'room/list': {
        const entry=data.rooms.find(r=>r.id===roomId);
        element('room-name').textContent=entry?.title ?? '';
        visibility=Number(entry?.public ?? 0);
        element('visibility').textContent=['Privat','Öffentlich','Nur mit Link'][visibility];
        element('menu-live').hidden=!visibility;
        element('menu-live').href='/live/'+roomId;
        setInvitation();
        break;
    }
    case 'paint/rejected':
        pending.length=0;gesture=null;repaint();notify(data.text);break;
    case 'text': manage.error(data.text); if (!element('management').hidden) send('room/state'); notify(data.text); status.value=data.text; submit.disabled=false; break;
    case 'user/login': {
        replacingPicture=false;state=null;canDraw=false;
        online.clear(); cursors.clear(); pending.length=0; gesture=null; saved=0; replaying=true;
        send('room/list'); send('room/state'); form.hidden=true; room.hidden= !element('management').hidden;
        if (sessionStorage.getItem('snapshot-created')===roomId) {sessionStorage.removeItem('snapshot-created');notify('Neuer Raum aus dem Zwischenstand angelegt.');}
        break;
    }
    case 'user/add': online.set(data.account,data.username); send('room/state'); break;
    case 'user/remove': online.delete(data.account); cursors.delete(data.account); presence(); placeCursors(); break;
    case 'cursor': if (data.account!==accountId) { cursors.set(data.account,{...data,at:Date.now()}); placeCursors(); } break;
    case 'paint/sync':
        closeToolPanels();element('tool-status').hidden=true;
        transfer={version:data.version,frames:[],events:[]};canDraw=false;
        pending.length=0;gesture=null;
        break;
    case 'paint/part': acceptPart(data);break;
    case 'paint/animate': if (!transfer) animatePicture();break;
    case 'paint/replay-start': replacingPicture=true;break;
    case 'paint/replay-end': replacingPicture=false;repaint();break;
    case 'paint/undo': {
        if (data.account === accountId) element('mobile-redo').disabled = false;
        const removed=picture.filter(s=>s.account===data.account && s.gesture===data.gesture);
        if (!removed.length) break;
        let keep=0;
        for (const s of picture) if (s.account!==data.account || s.gesture!==data.gesture) picture[keep++]=s;
        picture.length=keep;
        // A fill or erasure may affect pixels far from its seed. Otherwise only
        // repair the rectangle touched by the removed gesture.
        if ([...removed,...picture,...pending].some(s=>['fill','eraser','text'].includes(s.type))) {
            repaint();
        } else {
            let left=Infinity,top=Infinity,right=-Infinity,bottom=-Infinity;
            for (const s of removed) {
                const a=s.positionStart,b=s.positionEnd,pad=s.width+2;
                left=Math.min(left,a.x-pad,b.x-pad);right=Math.max(right,a.x+pad,b.x+pad);
                top=Math.min(top,a.y-pad,b.y-pad);bottom=Math.max(bottom,a.y+pad,b.y+pad);
            }
            ctx.save();ctx.beginPath();ctx.rect(Math.floor(left),Math.floor(top),Math.ceil(right)-Math.floor(left),Math.ceil(bottom)-Math.floor(top));ctx.clip();
            repaint();ctx.restore();
        }
        break;
    }
    case 'paint': {
        if (replacingPicture) {picture.push(data);break;}
        if (data.account === accountId) element('mobile-redo').disabled = true;
        const index=pending.findIndex(s=>s.account===data.account && s.gesture===data.gesture && s.positionEnd.x===data.positionEnd.x && s.positionEnd.y===data.positionEnd.y);
        const alreadyDrawn=index===0 && !gesture?.preview;
        if (index>=0) pending.splice(index,1);
        picture.push(data);
        if (!alreadyDrawn) {
            if (data.type==='eraser' || pending.length || index>=0 || gesture?.preview) repaint();
            else draw(data);
        }
        if (!replaying) saved=Date.now();
        break;
    }
    case 'paint/clear': element('mobile-redo').disabled=true; manage.refresh();picture.length=pending.length=0; gesture=null; if (!replacingPicture) repaint(); break;
    }
}

let interrupted=false, connecting=false;
const retryButton=element('retry-connection');
function disconnected() {
    stopAnimation();
    transfer=null;
    canDraw=false;gesture=null;pinch=null;touches.clear();pending.length=0;
    closeToolPanels(); element('tool-status').hidden=true; element('eraser-ring').setAttribute('hidden','');
    manage.disconnect();elToolbar(true);
    interrupted=true;
    element('network-status').value='Verbindung unterbrochen. Der letzte Bildstand bleibt sichtbar.';
    retryButton.hidden=false;
    retryButton.disabled=false;
}
function elToolbar(disabled) {element('toolbar').inert=disabled; element('menu').disabled=disabled; element('invite-open').disabled=disabled;}
function connected() {
    retryButton.hidden=true;
    if (!interrupted) return;
    interrupted=false;elToolbar(false);
    element('network-status').value='';
}
retryButton.onclick=()=>enterRoom();
window.addEventListener('offline',()=>{if (socket) socket.close();});
window.addEventListener('online',()=>{if (interrupted) enterRoom();});
function bindSocket(open) {
    const current=new WebSocket(endpoint);
    socket=current;
    current.onopen=()=>{if (current===socket) open();};
    current.onmessage=event=>{if (current===socket) receive(JSON.parse(event.data));};
    current.onclose=()=>{if (current===socket) disconnected();};
}
async function enterRoom() {
    if (connecting || (interrupted && socket && socket.readyState<WebSocket.CLOSING)) return;
    connecting=true;retryButton.disabled=true;
    submit.disabled = true;
    try {
        if (location.hash==='#confirm-facebook') {
            form.querySelector('h1').textContent='Bestätige deine E-Mail-Adresse';
            submit.hidden=true;
            status.value='Öffne den Bestätigungslink in der E-Mail, um die Facebook-Anmeldung abzuschließen.';
            return;
        }
        if (live) {
            form.hidden=true;room.hidden=false;room.classList.add('live');
            element('live-note').hidden=element('fullscreen').hidden=false;
            element('visibility').textContent='● Live';
            element('fullscreen').onclick=()=>document.fullscreenElement ? document.exitFullscreen() : room.requestFullscreen();
            endpoint.pathname=location.pathname+'/socket';
            bindSocket(()=>{element('live-note').textContent='Du schaust live zu.';socket.send('watch-delta');});
            return;
        }
        const mail=location.hash.match(/^#(verify|reset)=([a-f0-9]{64})$/);
        if (mail) {emailEntry(mail[1],mail[2]);return;}
        const response = await fetch('/auth/session', {cache: 'no-store'});
        if (!response.ok) throw new Error();
        const account = await response.json();
        if (query.has('public')) {await overview(account);return;}
        if (!account) {
            localStorage.removeItem('paint-room-overview');room.hidden=true;form.hidden=false;
            interrupted=false;retryButton.hidden=true;element('network-status').value='';
            if (query.has('room')) sessionStorage.setItem('return-room','/?room='+roomId);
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
            emailEntry();
            return;
        }
        const invitation=sessionStorage.getItem('invitation');
        if (invitation) {
            const reply=await fetch('/auth/invitation',{method:'POST',body:new URLSearchParams({token:invitation})});
            if (reply.ok) {
                sessionStorage.removeItem('invitation');
                location.replace('/?room='+encodeURIComponent((await reply.json()).id));
            } else if (reply.status===410) {
                sessionStorage.removeItem('invitation');
                history.replaceState(null,'','/');
                await overview(account);
                element('directory-error').value=await reply.text();
            } else throw new Error();
            return;
        }
        if (!query.has('room')) {
            if (sessionStorage.getItem('return-room')) afterLogin();
            else await overview(account);
            return;
        }
        sessionStorage.removeItem('return-room');
        accountId = account.id;
        submit.textContent = 'Erneut beitreten als ' + account.name;
        form.onsubmit = event => { event.preventDefault(); enterRoom(); };
        bindSocket(()=>socket.send(JSON.stringify({path:'user/login',data:{delta:true}})));
    } catch {
        if (interrupted) {disconnected();return;}
        status.value = 'Verbindung fehlgeschlagen. Versuch es erneut.';
        submit.textContent = 'Erneut versuchen';
        submit.disabled = false;
        form.onsubmit = event => { event.preventDefault(); enterRoom(); };
    } finally {connecting=false;}
}

document.querySelector('#logout').onclick = async () => {
    try {
        const response = await fetch('/auth/logout', {method: 'POST'});
        if (!response.ok) throw new Error();
        localStorage.removeItem('paint-room-overview');location.replace('/');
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

const clearDialog = element('clear-dialog');
element('clear').onclick = () => {
    element('clear-backup').checked=true;
    clearDialog.returnValue = '';
    clearDialog.showModal();
};
clearDialog.addEventListener('close', () => {
    if (element('clear').hidden) return;
    if (clearDialog.returnValue === 'clear') send('paint/clear',{backup:element('clear-backup').checked});
    else {
        element('clear').focus();
    }
});

const artistChoice=document.querySelector('[name=invite-role][value=artist]');
function setInvitation() {
    const artist=artistChoice.checked;
    artistChoice.disabled=state?.role!=='admin';
    const url=artist ? (shareToken ? location.origin+'/#invite='+shareToken : '') : (visibility ? location.origin+'/live/'+roomId : '');
    element('link').value=url;
    element('invite').disabled=!url;
    element('invite').textContent='Link kopieren';
    element('open-live').hidden=artist || !url;
    element('open-live').href=url;
    const hint=artist ? 'Gültig 7 Tage. Nach der Anmeldung erhältst du die Rolle Zeichner.' : visibility ? 'Mit diesem Link kannst du ohne Konto live zuschauen.' : 'In privaten Räumen ist der Zuschau-Link deaktiviert.';
    element('invite-hint').textContent=hint+(artistChoice.disabled?' Links zum Mitzeichnen vergibt der Raumadmin.':'');
}
for (const choice of document.querySelectorAll('[name=invite-role]')) choice.onchange=()=>{
    if (artistChoice.checked && !shareToken) send('room/invite',{role:'artist'});
    setInvitation();
};
element('invitation').addEventListener('beforetoggle',e=>{
    if (e.newState==='open') {
        shareToken='';
        document.querySelector('[name=invite-role][value=viewer]').checked=true;
        setInvitation();
    }
});
element('invite').onclick=async()=>{
    try {await navigator.clipboard.writeText(element('link').value);element('invite').textContent='✓ Kopiert';}
    catch {element('link').select();notify('Markierten Link kopieren.');}
};
for (const button of document.querySelectorAll('[popovertarget=directory]')) {
    button.removeAttribute('popovertarget');
    button.onclick=()=>location.assign(live?'/?public':'/');
}
element('palette').addEventListener('click', event => {
    if (mobile.matches && event.target.matches('input:enabled') && activeTool === 'eraser' && previousTool) {
        selectTool(previousTool);
        element('pen').hidePopover();
    }
});
element('palette').onchange = event => {
    send('room/color',{color:event.target.value});
    send('room/state');
    if (mobile.matches) element('pen').hidePopover();
};
element('exclusive').onchange=()=>{
    element('size').max=element('exclusive').checked ? 3 : 6;
    element('size').value=Math.min(Number(element('size').value),Number(element('size').max));
};
element('settings').addEventListener('change',event=>{
    if (!['pencil','brush','line','shape','eraser','fill','text','change','exclusive','size','color-mode'].includes(event.target.id)) return;
    element('size-label').hidden=element('color-mode').value==='free';
    const rules={size:element('size-label').hidden?0:Number(element('size').value)};
    for (const key of ['pencil','brush','line','shape','eraser','fill','text','change','exclusive']) rules[key]=element(key).checked;
    send('room/settings',rules);
});
for (const [tool,id] of Object.entries(tools)) {
    element(id).onclick = () => {
        if (mobile.matches) chooseMobileTool(tool);
        else selectTool(tool,true);
    };
}
for (const size of [2,4,8,14,24,68]) {
    const label=document.createElement('label');
    const radio=document.createElement('input');
    radio.type='radio'; radio.name='width'; radio.checked=size===width;
    radio.setAttribute('aria-label',size+' px');
    radio.value=String(size);
    label.hidden=size===68;
    radio.onchange=()=>{
        if (activeTool==='eraser') eraserWidth=size;
        else width=size;
        preview();
    };
    const dot=document.createElement('i');
    dot.style.width=dot.style.height=Math.min(size,32)+'px';
    label.append(radio,dot); element('widths').append(label);
}
for (const action of ['undo','redo']) element(action).onclick=()=>send('paint/'+action);
function closeToolPanels() {
    element('extras').hidePopover();
    element('pen').hidePopover();
}

function chooseMobileTool(tool) {
    closeToolPanels();
    selectTool(tool);
}

function updateToolStatus() {
    const chip = element('tool-status');
    const erasing = activeTool === 'eraser';
    const name = activeTool === 'shape' ? selectedShape().labels[0].textContent.trim() : element(tools[activeTool]).title;
    const color = colorNames.get(currentColor) ?? currentColor ?? '';
    const detail = erasing ? '×' : color + (['fill','text'].includes(activeTool) ? '' : ' · '+width+' px');
    chip.classList.toggle('erasing',erasing);
    chip.classList.toggle('light-ink',['Sonnengelb','Ocker'].includes(color));
    chip.querySelector('strong').textContent = erasing ? 'Radierer aktiv' : name;
    chip.querySelector('.status-detail').textContent = detail;
    chip.querySelector('.status-icon').style.setProperty('--icon',iconUrl(tools[activeTool]));
    chip.setAttribute('aria-label','Aktives Werkzeug: '+name+(erasing && previousTool
        ? ' – zurück zu '+element(tools[previousTool]).title : ', '+(erasing ? '' : detail)+' – Palette öffnen'));
}

function iconUrl(id) {
    return 'url("'+element(id).querySelector('img').getAttribute('src')+'")';
}

function renderToolControls() {
    const chip = element('tool-status');
    const bar = element('toolbar');
    const order = mobile.matches
        ? [tools[activeTool],tools[previousTool],'ink','undo','more-tools'].filter(Boolean)
        : [...Object.values(tools),'undo','redo','ink','more-tools'];
    order.forEach((id,index) => {
        if (bar.children[index] !== element(id)) bar.insertBefore(element(id),bar.children[index]);
    });
    chip.hidden = !canDraw || element(tools[activeTool]).hidden;
    for (const [tool,id] of Object.entries(tools)) {
        const button = element(id);
        const recent = tool === previousTool;
        button.classList.toggle('previous-tool',recent);
        button.setAttribute('aria-label',mobile.matches
            ? (recent ? 'Zu '+button.title+' wechseln' : button.title+(tool === activeTool ? ' (aktiv)' : ''))
            : button.title);
        const tile = element('tile-'+tool);
        tile.hidden = button.hidden;
        tile.classList.toggle('previous-tool',recent);
        tile.setAttribute('aria-checked',String(tool === activeTool));
        tile.tabIndex = tool === activeTool ? 0 : -1;
    }
    updateToolStatus();
}

for (const tool of ['pencil','eraser','line','shape','fill','text','brush']) {
    const id = tools[tool];
    const tile = document.createElement('button');
    tile.id = 'tile-'+tool;
    tile.setAttribute('role','radio');
    tile.textContent = element(id).title;
    tile.style.setProperty('--icon',iconUrl(id));
    tile.onclick = () => { chooseMobileTool(tool); element(id).focus(); };
    element('tool-grid').append(tile);
}
element('tool-grid').onkeydown = event => {
    const offsets = {ArrowRight:1,ArrowDown:1,ArrowLeft:-1,ArrowUp:-1};
    if (!Object.hasOwn(offsets,event.key)) return;
    event.preventDefault();
    const tiles = [...event.currentTarget.querySelectorAll('button:not([hidden])')];
    const next = tiles[(tiles.indexOf(event.target)+tiles.length+offsets[event.key])%tiles.length];
    next?.focus();
};
for (const id of [...Object.values(tools),'ink','undo','more-tools']) {
    const button = element(id);
    const label = document.createElement('span');
    label.className = 'tool-caption';
    label.textContent = ({ink:'Farbe','more-tools':'Mehr'})[id] ?? button.title;
    const img = button.querySelector('img');
    if (img) {
        const face = document.createElement('span');
        face.className = 'tool-face';
        img.replaceWith(face);
        face.append(img);
    }
    button.append(label);
}
for (const [panel,trigger] of [['extras','more-tools'],['pen','ink']]) {
    const button = element(trigger);
    button.setAttribute('aria-controls',panel);
    button.setAttribute('aria-expanded','false');
    element(panel).addEventListener('toggle',event => {
        button.setAttribute('aria-expanded',String(event.newState === 'open'));
    });
}
element('tool-status').onclick = () => {
    if (activeTool === 'eraser' && previousTool) chooseMobileTool(previousTool);
    else element('pen').showPopover();
};
element('mobile-redo').onclick = () => {
    closeToolPanels();
    element('redo').click();
};
mobile.addEventListener('change',() => { closeToolPanels(); renderToolControls(); });

function showEraserRing(event) {
    if (!mobile.matches || gesture?.tool !== 'eraser') return;
    const ring = element('eraser-ring');
    const table = element('table').getBoundingClientRect();
    const diameter = gesture.width * canvas.getBoundingClientRect().width / canvas.width;
    ring.style.width = ring.style.height = diameter+'px';
    ring.style.left = event.clientX-table.left+'px';
    ring.style.top = event.clientY-table.top+'px';
    ring.removeAttribute('hidden');
}

function setView(scale,x,y) {
    zoom=Math.max(0.5,Math.min(4,scale));
    canvas.style.setProperty('--zoom',zoom);
    const box=element('table').getBoundingClientRect();
    const sheet=canvas.getBoundingClientRect();
    const limitX=Math.max(0,(sheet.width-box.width)/2), limitY=Math.max(0,(sheet.height-box.height)/2);
    pan={x:Math.max(-limitX,Math.min(limitX,x)),y:Math.max(-limitY,Math.min(limitY,y))};
    canvas.style.setProperty('--pan-x',pan.x+'px');
    canvas.style.setProperty('--pan-y',pan.y+'px');
    document.querySelector('#zoom output').value=Math.round(100*zoom)+' %';
    placeCursors();
}
element('minus').onclick=()=>setView(zoom/1.2,pan.x,pan.y);
element('plus').onclick=()=>setView(zoom*1.2,pan.x,pan.y);
window.addEventListener('resize',()=>setView(zoom,pan.x,pan.y));

let cursorExpiry;
function placeCursors() {
    clearTimeout(cursorExpiry);
    if (!state) return;
    const table=element('table').getBoundingClientRect();
    const rect=canvas.getBoundingClientRect();
    const overlay=element('cursors');
    for (const [account,cursor] of cursors) {
        if (Date.now()-cursor.at>5000) {cursors.delete(account);continue;}
        const person=state.palettes.find(p=>p.account===account);
        if (!person) continue;
        const x=rect.left-table.left+cursor.x/1600*rect.width;
        const y=rect.top-table.top+cursor.y/1000*rect.height;
        const outside=x<0 || y<0 || x>table.width || y>table.height;
        let marker=element('cursor-'+account);
        if (!marker) {
            marker=document.createElement('button');
            marker.id='cursor-'+account;
            const arrow=document.createElement('img');arrow.alt='';
            marker.append(arrow,document.createElement('span'));overlay.append(marker);
        }
        marker.className=outside?'cursor edge':'cursor';
        marker.tabIndex=outside?0:-1;
        marker.lastChild.textContent=person.name+(outside ? (x<0?' ‹':x>table.width?' ›':y<0?' ↑':' ↓') : '');
        marker.style.setProperty('--ink',person.color);
        marker.style.setProperty('--label',['#f2c230','#c98a1b'].includes(person.color)?'var(--pr-ink)':'white');
        marker.style.left=Math.max(0,Math.min(table.width-marker.offsetWidth,x))+'px';
        marker.style.top=Math.max(0,Math.min(table.height-marker.offsetHeight,y))+'px';
        marker.onclick=()=>setView(zoom,pan.x+table.width/2-x,pan.y+table.height/2-y);
    }
    if (cursors.size) {
        const oldest=Math.min(...Array.from(cursors.values(),c=>c.at));
        cursorExpiry=setTimeout(placeCursors,Math.max(1,oldest+5001-Date.now()));
    }
    for (const marker of [...overlay.children]) if (!cursors.has(Number(marker.id.slice(7)))) marker.remove();
}
element('manual-redraw').onclick=()=>{
    element('actions').hidePopover();
    send('paint/redraw');
};
function publish(end, action=gesture, text) {
    const stroke={type:action.tool,color:action.color,width:action.width,gesture:action.id,account:accountId,
        positionStart:action.start,positionEnd:end};
    if (action.tool==='shape') stroke.shape=action.shape;
    if (text!==undefined) stroke.text=text;
    pending.push(stroke);
    send('paint',stroke);
    if (stroke.type==='eraser' || action.preview) repaint(); else draw(stroke);
    action.start=end;
}
function fingers() {
    const [a,b]=[...touches.values()];
    return {x:(a.x+b.x)/2,y:(a.y+b.y)/2,d:Math.max(1,Math.hypot(a.x-b.x,a.y-b.y))};
}
canvas.onpointerdown=event=>{
    stopAnimation();
    if (event.button!==0 || (mobile.matches && document.querySelector('#extras:popover-open,#pen:popover-open'))) return;
    canvas.setPointerCapture(event.pointerId);
    touches.set(event.pointerId,{x:event.clientX,y:event.clientY});
    if (touches.size===2) {
        element('eraser-ring').setAttribute('hidden','');
        gesture=null; repaint();
        pinch={...fingers(),zoom,pan};
        element('hint').hidden=true;
        return;
    }
    if (touches.size!==1 || !canDraw || pinch || element(tools[activeTool]).hidden) return;
    element('pen').hidePopover();
    gesture={id:crypto.randomUUID(),pointer:event.pointerId,start:point(event),tool:activeTool,width:toolWidth(),color:currentColor,moved:false};
    if (activeTool==='shape') gesture.shape=selectedShape().value;
    showEraserRing(event);
};
canvas.onpointermove=event=>{
    if (touches.has(event.pointerId)) touches.set(event.pointerId,{x:event.clientX,y:event.clientY});
    if (pinch && touches.size>=2) {
        const f=fingers(), table=element('table').getBoundingClientRect();
        const scale=Math.max(.5,Math.min(4,pinch.zoom*f.d/pinch.d));
        const ratio=scale/pinch.zoom;
        const x=pinch.x-table.left-table.width/2, y=pinch.y-table.top-table.height/2;
        setView(scale,pinch.pan.x*ratio+f.x-pinch.x+x*(1-ratio),pinch.pan.y*ratio+f.y-pinch.y+y*(1-ratio));
        return;
    }
    if (!canDraw || pinch) return;
    const end=point(event);
    if (performance.now()-lastCursor>=34) {send('cursor',end);lastCursor=performance.now();}
    if (gesture?.pointer!==event.pointerId) return;
    showEraserRing(event);
    if (gesture.tool==='text' || gesture.tool==='fill') return;
    gesture.moved=true;
    if (gesture.tool==='line' || gesture.tool==='shape') {
        gesture.preview={type:gesture.tool,shape:gesture.shape,gesture:gesture.id,color:gesture.color,width:gesture.width,
            account:accountId,positionStart:gesture.start,positionEnd:end};
        repaint();
    } else publish(end);
};
const textDialog=element('text-dialog');
let textAction;
textDialog.addEventListener('close',()=>{
    const text=element('canvas-text').value.trim();
    if (textDialog.returnValue==='insert' && text && textAction && canDraw && state?.rules.text!==false) publish(textAction.start,textAction,text);
    textAction=null;
});
function finish(event,cancelled) {
    if (gesture?.pointer===event.pointerId) {
        element('eraser-ring').setAttribute('hidden','');
        if (!cancelled) {
            const end=point(event);
            if (gesture.tool==='text') {
                textAction=gesture;textAction.start=end;
                element('canvas-text').value='';textDialog.returnValue='';
                textDialog.showModal();element('canvas-text').focus();
            } else if (gesture.tool==='fill') {
                gesture.start=end;publish(end);
            } else if (!gesture.moved || gesture.preview || end.x!==gesture.start.x || end.y!==gesture.start.y) publish(end);
        }
        const hadPreview=Boolean(gesture.preview);
        gesture=null;
        if (hadPreview) repaint();
    }
    touches.delete(event.pointerId);
    if (!touches.size) pinch=null;
}
canvas.onpointerup=e=>finish(e,false);
canvas.onlostpointercapture=canvas.onpointercancel=e=>finish(e,true);
let sheetY;
element('pen').addEventListener('touchstart',e=>{sheetY=e.touches[0].clientY;},{passive:true});
element('pen').addEventListener('touchend',e=>{
    if (mobile.matches && !element('pen').scrollTop && e.changedTouches[0].clientY-sheetY>64) element('pen').hidePopover();
});
