const el=id=>document.getElementById(id);
let promptEvent;
const ios=/iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform==='MacIntel' && navigator.maxTouchPoints>1);
const standalone=()=>matchMedia('(display-mode: standalone)').matches || navigator.standalone===true;
let visits=0;
try {
    visits=Number(localStorage.getItem('paint-visits') || 0)+1;
    localStorage.setItem('paint-visits',String(visits));
} catch {}
function updateOffer() {
    const enabled=!standalone() && Boolean(promptEvent || ios);
    el('install-app').hidden=!enabled;
    let snooze=0;
    try {snooze=Number(localStorage.getItem('paint-install-later'));} catch {}
    el('install-card').hidden=!enabled || visits<2 || !matchMedia('(max-width: 760px)').matches || snooze>Date.now();
}
async function install() {
    if (promptEvent) {
        const offer=promptEvent;promptEvent=null;
        await offer.prompt();await offer.userChoice;updateOffer();
    } else if (ios) el('ios-install').showModal();
}
el('install-app').onclick=el('install-now').onclick=install;
el('install-later').onclick=()=>{
    try {localStorage.setItem('paint-install-later',String(Date.now()+30*86400000));} catch {}
    el('install-card').hidden=true;
};
window.addEventListener('beforeinstallprompt',event=>{event.preventDefault();promptEvent=event;updateOffer();});
window.addEventListener('appinstalled',()=>{promptEvent=null;el('install-app').hidden=el('install-card').hidden=true;});
updateOffer();
if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('/sw.js',{scope:'/',updateViaCache:'none'}).then(registration=>{
        let reload=false;
        function offer() {
            if (!registration.waiting || !navigator.serviceWorker.controller) return;
            el('app-update').hidden=false;
            el('restart-app').onclick=()=>{
                reload=true;registration.waiting?.postMessage('SKIP_WAITING');
            };
        }
        offer();
        registration.addEventListener('updatefound',()=>registration.installing?.addEventListener('statechange',offer));
        navigator.serviceWorker.addEventListener('controllerchange',()=>{if (reload) location.reload();});
    }).catch(()=>{});
}
