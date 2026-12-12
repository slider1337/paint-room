const el = id => document.getElementById(id);
const form = el('paint-room-login');
const output = form.querySelector('output');

async function post(path, fields) {
    const response = await fetch(path,{method:'POST',body:new URLSearchParams(fields)});
    if (!response.ok) throw new Error(await response.text() || 'Die Anfrage ist fehlgeschlagen.');
    return response;
}
export function afterLogin() {
    const target=sessionStorage.getItem('return-room');
    sessionStorage.removeItem('return-room');
    location.replace(target && /^\/(?:\?room=(?:main|[a-f0-9]{24}))?$/.test(target) ? target : '/');
}

export function emailEntry(initial='register', token='') {
    form.hidden=false;
    const actions={
        register:['Konto erstellen','Mit E-Mail registrieren','Schon ein Konto? Anmelden'],
        login:['Anmelden','Mit E-Mail anmelden','Konto erstellen'],
        forgot:['Passwort zurücksetzen','Link anfordern','Zur Anmeldung'],
        pending:['Bestätige deine E-Mail-Adresse','E-Mail erneut senden','Andere Adresse verwenden'],
        verify:['E-Mail-Adresse bestätigen','Bestätigen und weiter zu meinen Räumen','Zur Anmeldung'],
        reset:['Neues Passwort festlegen','Neues Passwort speichern','Zur Anmeldung']
    };
    let mode;
    function show(next) {
        mode=next;
        const [title,submit,switchText]=actions[mode];
        const social=mode==='register' || mode==='login';
        form.querySelector('h1').textContent=title;
        el('providers').hidden=!social;
        el('email-entry').hidden=false;
        form.querySelector('button').hidden=true;
        const rows={name:mode==='register',email:social || mode==='forgot',password:social || mode==='reset',consent:mode==='register'};
        for (const [field,active] of Object.entries(rows)) {
            const input=form.elements.namedItem(field);
            el(field+'-row').hidden=!active;
            input.disabled=!active;
            input.required=active;
        }
        const pwd=form.elements.namedItem('password');
        pwd.minLength=mode==='login'?1:8;
        pwd.autocomplete=mode==='login'?'current-password':'new-password';
        pwd.value=''; pwd.type='password';
        el('reveal').textContent='Passwort anzeigen';
        el('reveal').hidden=!rows.password;
        el('pwd-tip').hidden=!(mode==='register' || mode==='reset');
        el('pwd-tip').classList.remove('valid');
        el('confirmed').hidden=mode!=='pending';
        el('email-submit').textContent=submit;
        el('entry-switch').textContent=switchText;
        el('forgot').hidden=mode!=='login';
        el('entry-info').textContent=mode==='pending'?'Wir haben einen Bestätigungslink an '+form.elements.email.value+' geschickt. Er gilt 24 Stunden. Prüfe auch deinen Spam-Ordner.':social?'oder mit E-Mail':'';
        output.value='';
    }
    el('confirmed').onclick=async()=>{
        try {
            const response=await fetch('/auth/session',{cache:'no-store'});
            if (response.ok && await response.json()) afterLogin();
            else output.value='Öffne zuerst den Bestätigungslink in deiner E-Mail.';
        } catch {output.value='Die Sitzung konnte nicht geprüft werden.';}
    };
    form.elements.password.addEventListener('input',()=>{
        el('pwd-tip').classList.toggle('valid',Array.from(form.elements.password.value).length>=8);
    });
    el('reveal').onclick=()=>{
        const pwd=form.elements.password;
        pwd.type=pwd.type==='password'?'text':'password';
        el('reveal').textContent=pwd.type==='password'?'Passwort anzeigen':'Passwort verbergen';
    };
    el('entry-switch').onclick=()=>show(mode==='register'?'login':mode==='pending'||mode==='login'?'register':'login');
    el('forgot').onclick=()=>show('forgot');
    for (const field of form.querySelectorAll('#email-entry input')) {
        const error=document.createElement('small');
        error.id='error-'+field.name;error.className='field-error';
        field.setAttribute('aria-describedby',error.id);
        field.parentElement.append(error);
        field.oninvalid=()=>{field.setAttribute('aria-invalid','true');error.textContent=field.validationMessage;};
        field.oninput=()=>{field.removeAttribute('aria-invalid');error.textContent='';};
    }
    form.onsubmit=async event=>{
        event.preventDefault();
        const fields=Object.fromEntries(new FormData(form));
        fields.token=token;
        fields.email=form.elements.email.value;
        el('email-submit').disabled=true;
        try {
            await post('/auth/email/'+(mode==='pending'?'resend':mode),fields);
            if (mode==='register') show('pending');
            else if (mode==='pending') output.value='Erneut gesendet.';
            else if (mode==='forgot') {show('login');output.value='Wenn ein Konto vorhanden ist, erhältst du einen Link per E-Mail.';}
            else afterLogin();
        } catch (error) {output.value=error.message;}
        finally {el('email-submit').disabled=false;}
    };
    show(initial);
}

export async function overview(account) {
    form.hidden=true;
    el('overview').hidden=false;
    el('account-menu').textContent=account?.name || 'Anmelden';
    el('new-room').hidden=!account;
    if (!account) {
        el('account-menu').removeAttribute('popovertarget');
        el('account-menu').onclick=()=>location.assign('/');
    }
    el('overview-logout').onclick=async()=>{await post('/auth/logout',{});localStorage.removeItem('paint-room-overview');location.replace('/');};
    const response=await fetch('/auth/rooms',{cache:'no-store'});
    if (!response.ok) throw new Error('Die Räume konnten nicht geladen werden.');
    const rooms=await response.json();
    try {
        localStorage.setItem('paint-room-overview',JSON.stringify({until:Date.now()+86400000,titles:rooms.map(room=>room.title)}));
    } catch {}

    function card(room,featured) {
        const a=document.createElement('a');
        a.className=featured?'room-card recent':'room-card';
        a.href=account && room.role?'/?room='+room.id:'/live/'+room.id;
        const img=document.createElement('img');
        img.src='/auth/preview/'+room.id; img.alt=''; img.loading=featured?'eager':'lazy';
        const title=document.createElement('strong');title.textContent=room.title;
        const info=document.createElement('small');
        const role={admin:'Raumadmin',artist:'Zeichner',viewer:'Zuschauer'}[room.role];
        info.textContent=[[ 'Privat','Öffentlich','Nur mit Link'][room.public],role || (room.creator && 'von '+room.creator)].filter(Boolean).join(' · ');
        const avatars=document.createElement('span');
        for (const artist of JSON.parse(room.avatars || '[]')) {
            const badge=document.createElement('i');
            badge.className='avatar';
            badge.style.setProperty('--member-color',artist.color);
            badge.title=artist.name;
            badge.textContent=artist.name.trim().split(/\s+/).slice(0,2).map(word=>Array.from(word)[0]).join('');
            avatars.append(badge);
        }
        const active=document.createElement('span');
        active.textContent=(room.artists?room.artists+' zeichnen':'Niemand zeichnet')+' · '+room.viewers+' schauen zu · '+room.members+' Mitglieder';
        a.append(img,title,info);
        if (avatars.childElementCount) a.append(avatars);
        a.append(active);
        if (featured && room.edited) {
            const when=document.createElement('small');
            when.textContent='Zuletzt von dir bearbeitet: '+new Intl.DateTimeFormat('de-DE',{dateStyle:'short',timeStyle:'short'}).format(room.edited*1000);
            a.append(when);
        }
        if (featured) {
            const resume=document.createElement('b');resume.textContent='Fortsetzen';a.append(resume);
        }
        return a;
    }
    function render() {
        const root=el('room-cards');root.replaceChildren();
        const query=el('room-search').value.toLocaleLowerCase('de');
        const matches=rooms.filter(room=>room.title.toLocaleLowerCase('de').includes(query));
        const recent=matches.filter(r=>r.visited && r.role).slice(0,3);
        for (const [heading,list] of [['Zuletzt geöffnet',recent],['Meine Räume',matches.filter(r=>r.role)],['Öffentliche Räume',matches.filter(r=>r.public===1)]]) {
            if (!list.length) continue;
            const h=document.createElement('h2');h.textContent=heading;
            const grid=document.createElement('div');grid.className='room-grid';
            list.forEach((room,i)=>grid.append(card(room,heading==='Zuletzt geöffnet' && !i)));
            root.append(h,grid);
        }
        if (!root.childElementCount) root.textContent=query?'Keine passenden Räume.':'Noch keine Räume.';
    }
    el('room-search').oninput=render;render();
    const modal=el('new-dialog');
    el('new-room').onclick=()=>modal.showModal();
    if (account && new URLSearchParams(location.search).get('view')==='neu') modal.showModal();
    el('cancel-new').onclick=()=>modal.close();
    el('new-form').onsubmit=async event=>{
        event.preventDefault();
        const button=event.submitter;button.disabled=true;
        try {
            const result=await post('/auth/rooms',Object.fromEntries(new FormData(event.target)));
            location.assign('/?room='+(await result.json()).id);
        } catch(error) {event.target.querySelector('output').value=error.message;button.disabled=false;}
    };
}
