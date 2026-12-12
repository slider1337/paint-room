const el=id=>document.getElementById(id);
const roles={admin:'Raumadmin',artist:'Zeichner',viewer:'Zuschauer',removed:'Mitglied entfernen'};
const stamp=seconds=>new Intl.DateTimeFormat('de-DE',{dateStyle:'short',timeStyle:'short'}).format(seconds*1000);

export function management(roomId,send) {
    let role='viewer', section='snapshots', entries=[], selected, openedBy;
    const screen=el('management'), editor=el('settings'), detail=el('snapshot-detail');
    const image=id=>'/auth/snapshot/'+encodeURIComponent(roomId)+'/'+id;
    const info=entry=>stamp(entry.created)+' · '+(entry.author?'gespeichert von '+entry.author:'automatisch gesichert');
    function close() {
        screen.hidden=true;
        el('paint-room').hidden=false;
        for (const id of ['restore-dialog','fork-dialog','clear-dialog']) {
            if (el(id).open) el(id).close('cancel');
        }
        el('menu').focus();
    }
    function open(tab) {
        if (role==='viewer') return;
        section=tab==='settings' && role==='admin'?'settings':'snapshots';
        screen.hidden=false;
        el('actions').hidePopover();
        el('paint-room').hidden=true;
        editor.hidden=section!=='settings';
        el('snapshot-page').hidden=!editor.hidden;
        el('tab-settings').hidden=role!=='admin';
        el('tab-settings').setAttribute('aria-pressed',String(!editor.hidden));
        el('tab-snapshots').setAttribute('aria-pressed',String(editor.hidden));
        el('clear-zone').hidden=el('restore-box').hidden=role!=='admin';
        send(editor.hidden?'room/snapshots':'room/admin');
    }
    el('manage-back').onclick=close;
    for (const tab of ['settings','snapshots']) {
        el('tab-'+tab).onclick=()=>open(tab);
        el(tab+'-open').onclick=()=>{open(tab);el('manage-back').focus();};
    }
    function render() {
        const list=el('snapshot-list');
        list.replaceChildren();
        if (!entries.length) list.textContent='Noch keine Zwischenstände.';
        for (const entry of entries) {
            const button=document.createElement('button'), thumb=document.createElement('img'), title=document.createElement('strong'), meta=document.createElement('small');
            thumb.src=image(entry.id);thumb.alt='';thumb.loading='lazy';
            title.textContent=entry.name;meta.textContent=info(entry);
            button.append(thumb,title,meta);
            button.setAttribute('aria-pressed',String(selected===entry.id));
            button.onclick=()=>{selected=entry.id;render();list.querySelector('[aria-pressed=true]').focus();};
            list.append(button);
        }
        const entry=entries.find(e=>e.id===selected);
        detail.hidden=!entry;
        if (!entry) return;
        el('snapshot-image').src=image(entry.id);
        el('snapshot-title').textContent=entry.name;
        el('snapshot-info').textContent=info(entry);
    }
    el('snapshot-save').onclick=()=>{el('snapshot-save').disabled=true;send('room/snapshot-save');};
    for (const action of ['restore','fork']) {
        const dialog=el(action+'-dialog');
        el(action+'-open').onclick=()=>{
            openedBy=selected;
            if (action==='restore') {
                el('before-image').src=image('current')+'?t='+Date.now();
                el('after-image').src=image(selected);
            } else {
                el('fork-image').src=image(selected);el('fork-name').value=el('snapshot-title').textContent;
                el('fork-visibility').value='0';
            }
            dialog.returnValue='cancel';
            dialog.showModal();
        };
        dialog.addEventListener('close',()=>{
            if (dialog.returnValue!==action || screen.hidden) return;
            if (action==='restore') send('room/snapshot-restore',{id:openedBy});
            else send('room/snapshot-fork',{id:openedBy,name:el('fork-name').value,visibility:Number(el('fork-visibility').value)});
        });
    }
    el('admin-visibility').onchange=e=>send('room/visibility',{visibility:Number(e.target.value)});
    el('distribute').onclick=()=>send('room/distribute');
    function members(rows) {
        el('member-editor').replaceChildren();el('distribution').replaceChildren();
        for (const p of rows) {
            const label=document.createElement('label'), select=document.createElement('select');
            label.textContent=p.name+(p.email?' · '+p.email:'');
            for (const [key,title] of Object.entries(roles)) select.add(new Option(title,key));
            select.value=p.role;
            select.onchange=()=>{
                if (select.value==='removed' && !confirm(p.name+' aus dem Raum entfernen?')) { select.value=p.role;return; }
                send('room/member',{account:p.account,role:select.value});
            };
            label.append(select);el('member-editor').append(label);
            if (!p.color) continue;
            const line=document.createElement('p');line.className='person-colors';line.append(p.name);
            for (const color of JSON.parse(p.palette)) {
                const swatch=document.createElement('span');
                swatch.className=color===p.color?'swatch selected':'swatch';swatch.style.setProperty('--member-color',color);
                swatch.setAttribute('aria-label',color);line.append(swatch);
            }
            el('distribution').append(line);
        }
    }
    return {
        state(next,visibility) {
            role=next;el('snapshots-open').hidden=role==='viewer';el('admin-visibility').value=String(visibility);
            if (screen.hidden) return;
            if (role==='viewer') close();
            else if (role!=='admin' && section==='settings') open('snapshots');
            else {el('clear-zone').hidden=el('restore-box').hidden=el('tab-settings').hidden=role!=='admin';if (section==='settings') send('room/admin');}
        },
        entries(data) {
            entries=data.entries;
            selected=[data.selected,selected,entries[0]?.id].find(id=>entries.some(e=>e.id===id));
            el('snapshot-save').disabled=false;
            if (data.action==='room/snapshot-save') el('manage-status').value='Zwischenstand gespeichert.';
            if (data.action==='room/snapshot-restore') el('manage-status').value='Zwischenstand wiederhergestellt.';
            render();
        },
        members,
        refresh() {if (!screen.hidden && section==='snapshots') send('room/snapshots');},
        error(message) {el('manage-status').value=message;el('snapshot-save').disabled=false;},
        disconnect() {if (!screen.hidden) close();},
    };
}
