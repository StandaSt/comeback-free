/* Co-Link předává vlastní worker, ověřenou obnovu i její diagnostiku společnému klientovi. */
(() => {
  'use strict';
  // Koren aplikace vychazi ze stranky, aby fungovaly nove i puvodni adresy skriptu.
  const root=new URL('./',location.href);
  let registration=null;
  let client=null;
  // Synchronizaci spustíme až po ověření připojení Co-Linku a jeho vlastního CSRF tokenu.
  function configure(vapid,csrf){
    const endpoint=new URL('api.php?akce=push_obnova',root);
    const {create,post}=window.CB_PUSH_OBNOVA;
    if(!client){client=create({root:root.href,vapid,proof:csrf,label:'Co-Link',request:data=>post(endpoint,csrf,data,'X-Co-Csrf')});client.start();}
  }
  // Uchovame primo registraci Co-Linku, nikoli obecne ready, ktere muze patrit IS.
  function prepare(){
    if(!('serviceWorker'in navigator))return Promise.reject(new Error('Toto zařízení nepodporuje upozornění.'));
    if(!registration)registration=navigator.serviceWorker.register(new URL('sw.js',root).href,{scope:root.href})
      .then(r=>{if(r.scope!==root.href)throw new Error('Registrace upozornění nepatří Co-Linku.');return r;})
      .catch(e=>{registration=null;throw e;});
    return registration;
  }
  // Souhlas vyzadujeme primo pri kliknuti, pred cekanim na worker nebo sit.
  async function enable(vapid){
    if(!('Notification'in window)||!('PushManager'in window)||!vapid)throw new Error('Toto zařízení nyní nepodporuje upozornění.');
    if(/iPad|iPhone|iPod/.test(navigator.userAgent)&&!matchMedia('(display-mode: standalone)').matches&&!navigator.standalone)
      throw new Error('Na iPhonu nejprve přidejte Co-Link na plochu. Potom ho otevřete jeho ikonou a povolte oznámení v nastavení Co-Linku.');
    if(!client)throw new Error('Nejdřív otevřete Co-Link pod svým účtem.');
    // Sdílený klient kontroluje HTTP 410 i u odběru, který prohlížeč stále vrací.
    const result=await client.sync(true);
    if(!result?.saved)throw new Error('Oznámení se nepodařilo uložit. Zkuste to znovu.');
  }
  // Stav se zobrazuje u tlacitka; uspech potvrzujeme az po ulozeni odberu serverem.
  function show(container,vapid,observe=async()=>{}){
    const box=document.createElement('div'),status=document.createElement('p'),button=document.createElement('button');
    status.className='hint';status.setAttribute('role','status');status.textContent='Pro upozornění na nové zprávy povolte oznámení na tomto zařízení. Přidání ikony na plochu je samostatný krok.';
    button.type='button';button.className='primary';button.textContent='Povolit oznámení';box.append(status,button);container.append(box);
    observe('Notification'in window?Notification.permission:'unsupported').catch(()=>{status.textContent='Stav oznámení se nepodařilo zaznamenat.';});
    button.addEventListener('click',async()=>{
      button.disabled=true;
      try{await enable(vapid);status.textContent='Oznámení Co-Linku jsou na tomto zařízení zaregistrována.';button.hidden=true;}
      catch(e){status.textContent=e.message||'Oznámení se nepodařilo zaregistrovat. Zkuste to znovu.';}
      finally{
        button.disabled=false;
        try{await observe('Notification'in window?Notification.permission:'unsupported');}
        catch(_){status.textContent='Stav oznámení se nepodařilo zaznamenat. Zkuste to znovu.';}
      }
    });
  }
  window.CoPush={prepare,show,configure};
})();
