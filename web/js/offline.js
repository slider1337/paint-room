try {
    const saved=JSON.parse(localStorage.getItem('paint-room-overview'));
    if (saved?.until>Date.now() && Array.isArray(saved.titles)) {
        document.querySelector('#last-rooms').hidden=!saved.titles.length;
        for (const title of saved.titles) {
            const item=document.createElement('li');item.textContent=title;document.querySelector('ul').append(item);
        }
    }
} catch {}
document.querySelector('#retry').onclick=()=>location.reload();
window.addEventListener('online',()=>location.reload(),{once:true});
