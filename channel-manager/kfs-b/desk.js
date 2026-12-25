for (const b of document.querySelectorAll('[data-kb-open]')) b.onclick=()=>document.getElementById(b.dataset.kbOpen)?.showModal();
for (const b of document.querySelectorAll('[data-kb-close]')) b.onclick=()=>b.closest('dialog').close();
for (const f of document.querySelectorAll('[data-leave]')) f.onsubmit=()=>confirm('Check out '+f.dataset.leave+'?'+(Number(f.dataset.due)>0?' ₹'+f.dataset.due+' outstanding on the stay.':''));
document.getElementById('kbDate')?.addEventListener('change',e=>{if(e.target.value) location.href='admin.php?date='+encodeURIComponent(e.target.value)});
const kbStart=document.querySelector('#kbBlock [name=check_in]');
kbStart?.addEventListener('change',()=>{
  if(!kbStart.value) return;
  const end=kbStart.form.elements.check_out;
  end.min=new Date(kbStart.valueAsNumber+86400000).toISOString().slice(0,10);
  if(end.value<end.min) end.value=end.min;
});
const kbForm=document.getElementById('addBookingForm'), kbParams=new URLSearchParams(location.search);
if(kbForm && kbParams.get('quick')==='new'){
 const f=kbForm.elements;
 if(kbParams.has('unit') && Array.from(f.room_id.options).some(o=>o.value===kbParams.get('unit'))) f.room_id.value=kbParams.get('unit');
 const d=kbParams.get('date')||new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Kolkata'}).format(new Date());
 f.check_in.value=d;
 if(f.check_in.value){
   f.check_out.value=new Date(f.check_in.valueAsNumber+86400000).toISOString().slice(0,10);
   calcNights();
 }
 f.guest_name.focus({preventScroll:true});
}
document.querySelector('[data-kb-week]')?.addEventListener('change',e=>{if(e.target.value) location.href='admin.php?section=calendar&view='+(e.target.closest('.kbMonth')?'month':'week')+'&ws='+encodeURIComponent(e.target.value)});
// New booking / Block dates sheet (kfs-b/booking.php). The server re-validates everything on save.
const kbBook=document.getElementById('kbBook');
if(kbBook){
 const f=kbBook.querySelector('form'),E=f.elements,today=kbBook.dataset.today,rooms=JSON.parse(kbBook.dataset.rooms);
 const ota=['airbnb','booking.com','agoda','makemytrip'],$=s=>kbBook.querySelector(s);
 const add=(d,n)=>{const t=new Date(d+'T00:00:00Z');t.setUTCDate(t.getUTCDate()+n);return t.toISOString().slice(0,10)};
 const nights=()=>E.check_in.value&&E.check_out.value?Math.round((Date.parse(E.check_out.value)-Date.parse(E.check_in.value))/864e5):0;
 const rupee=n=>'₹'+Number(n).toLocaleString('en-IN',{maximumFractionDigits:2});
 let mode='booking',seq=0,list=null,failed=false,busy=false;
 const say=(el,text)=>{el.hidden=!text;el.textContent=text||''};
 function setMode(m){
  mode=m;kbBook.dataset.mode=m;E.action.value=m==='block'?'block_date':'add_booking';
  $('#kbBookTitle').textContent=m==='block'?'Block dates':'New booking';
  kbBook.querySelectorAll('[data-kb-mode]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.kbMode===m)));
  kbBook.querySelectorAll('fieldset[data-kb-guest]').forEach(x=>x.disabled=m==='block');
  $('[data-kb-label=in]').textContent=m==='block'?'First night':'Check-in';
  $('[data-kb-label=out]').textContent=m==='block'?'Reopens':'Check-out';
  $('[data-kb-block-note]').hidden=m!=='block';
  refresh();
 }
 function count(k,d){const i=E[k],v=Math.max(k==='adults'?1:0,Math.min(40,+i.value+d));i.value=v;$('[data-kb-count='+k+']').textContent=v}
 function choice(r){
  const q=list&&list.find(x=>x.room_id===r.id),a=+E.adults.value,c=+E.children.value,claim=mode==='booking'&&ota.includes(E.source.value);
  const over=mode==='booking'&&(a>r.maxAdults||c>r.maxChildren);
  const why=!list?'':!q?'Unavailable':!q.available?(claim?'Booked or blocked · an imported block for this booking can be claimed':'Booked or blocked'):over?'Over capacity · max '+r.maxAdults+' adults, '+r.maxChildren+' children':'';
  return {r,q,why,disabled:!!list&&!!q&&!q.available&&!claim,price:q&&q.quote!=null&&mode==='booking'?q.quote:null};
 }
 function render(){
  const sel=E.room_id,keep=sel.value,opts=rooms.map(choice);
  const n=nights(),valid=E.check_in.value&&E.check_out.value&&n>=1&&n<=(mode==='block'?366:60)&&(mode==='block'||E.check_in.value>=today);
  kbBook.querySelectorAll('[data-kb-nights]').forEach(b=>b.setAttribute('aria-pressed',String(n===+b.dataset.kbNights)));
  say($('[data-kb-alert]'),!valid&&E.check_in.value?(mode==='block'?'Choose 1–366 nights.':'Choose 1–60 nights starting today or later.'):failed?'Could not check availability. The server still checks before saving.':'');
  sel.replaceChildren();
  if(!valid){sel.append(new Option('Choose dates first',''));sel.disabled=true}
  else{
   sel.disabled=false;sel.append(new Option(busy?'Checking availability…':'Choose accommodation',''));
   for(const o of opts){const op=new Option(o.r.name+(o.why?' — '+o.why:o.price!=null?' · '+rupee(o.price):''),o.r.id);op.disabled=o.disabled;sel.append(op)}
   const free=opts.filter(o=>!o.disabled);
   sel.value=free.some(o=>o.r.id===keep)?keep:'';
   if(!sel.value&&list&&mode==='booking'){const first=free.find(o=>!o.why&&o.r.unit);if(first)sel.value=first.r.id}
   $('[data-kb-label=room]').textContent=(mode==='block'?'Room':'Room or package')+(list?' · '+opts.filter(o=>!o.disabled&&!o.why).length+' available':'');
  }
  const cur=opts.find(o=>o.r.id===sel.value);
  say($('[data-kb-hint]'),cur&&cur.why?cur.why+'.':'');
  const agreed=E.kb_agreed.value.trim(),total=mode==='block'?0:agreed!==''?Number(agreed):cur&&cur.price!=null?cur.price:null;
  E.amount.value=total==null?'':String(total);
  const box=$('[data-kb-total]');
  if(valid&&cur){box.innerHTML='<b></b><small></small>';box.firstChild.textContent=mode==='block'?cur.r.name:total==null?'Price on request':rupee(total);
   box.lastChild.textContent=n+' night'+(n===1?'':'s')+(mode==='block'?' · until '+new Date(E.check_out.value+'T00:00:00Z').toLocaleDateString('en-GB',{day:'numeric',month:'short',timeZone:'UTC'}):agreed!==''?' · agreed price':total!=null?' · incl. '+rupee(Math.round(total-total/1.05))+' GST':'')}
  else{box.innerHTML='<b>—</b><small>Choose dates and a room</small>'}
  const ready=valid&&!!cur&&(mode==='block'||(E.guest_name.value.trim()!==''&&total!=null));
  const btn=$('[data-kb-submit]');btn.disabled=!ready;btn.textContent=mode==='block'?'Block dates →':'Save booking →';
 }
 async function refresh(){
  const n=nights(),id=++seq;list=null;failed=false;
  if(!(E.check_in.value&&E.check_out.value&&n>=1)){busy=false;render();return}
  busy=true;render();
  try{
   const q=new URLSearchParams({ajax:'edit_room_availability',id:'0',check_in:E.check_in.value,check_out:E.check_out.value,adults:E.adults.value,children:E.children.value});
   const r=await fetch('admin.php?'+q,{credentials:'same-origin',headers:{Accept:'application/json'}}),j=await r.json();
   if(id!==seq)return;if(!j.ok)throw new Error(j.error);list=j.rooms;
  }catch{if(id!==seq)return;failed=true}
  busy=false;render();
 }
 kbBook.addEventListener('click',e=>{
  const b=e.target.closest('button');if(!b)return;
  if(b.dataset.kbMode&&b.dataset.kbMode!==mode)setMode(b.dataset.kbMode);
  if(b.dataset.kbNights&&E.check_in.value){E.check_out.value=add(E.check_in.value,+b.dataset.kbNights);refresh()}
  if(b.dataset.kbStep){const [k,d]=b.dataset.kbStep.split(':');count(k,+d);refresh()}
 });
 E.check_in.addEventListener('change',()=>{if(!E.check_in.value)return;const n=nights();E.check_out.min=add(E.check_in.value,1);E.check_out.value=add(E.check_in.value,n>=1&&n<=60?n:1);refresh()});
 E.check_out.addEventListener('change',refresh);
 for(const k of ['room_id','source','guest_name','kb_agreed'])E[k].addEventListener(k==='room_id'||k==='source'?'change':'input',render);
 f.addEventListener('submit',e=>{
  render();const btn=$('[data-kb-submit]');
  if(btn.disabled||f.dataset.sent){e.preventDefault();return}
  if(mode==='booking'&&!f.reportValidity()){e.preventDefault();return}
  f.dataset.sent='1';btn.disabled=true;btn.textContent='Saving…';
 });
 window.kbOpenBooking=({mode:m='booking',unit='',date=''}={})=>{
  delete f.dataset.sent;
  const start=/^\d{4}-\d{2}-\d{2}$/.test(date)&&(m==='block'||date>=today)?date:today;
  E.check_in.value=start;E.check_out.min=add(start,1);E.check_out.value=add(start,1);
  E.room_id.replaceChildren(new Option('',unit));E.room_id.value=unit;
  kbBook.showModal();setMode(m);
  (m==='block'?E.room_id:E.guest_name).focus({preventScroll:true});
 };
 document.addEventListener('click',e=>{
  const a=e.target.closest('a[href*="quick=new"],[data-kb-book]');
  if(!a||e.metaKey||e.ctrlKey||e.shiftKey)return;
  e.preventDefault();
  const p=a.dataset.kbBook?new URLSearchParams():new URL(a.href,location.href).searchParams;
  kbOpenBooking({mode:a.dataset.kbBook||'booking',unit:p.get('unit')||'',date:p.get('date')||''});
 });
 const p=new URLSearchParams(location.search);
 if(p.get('quick')==='new'&&!document.getElementById('addBookingForm'))kbOpenBooking({unit:p.get('unit')||'',date:p.get('date')||''});
}
// Check-in sheets on Today: one guest block per adult, foreign-national details when needed.
for(const d of document.querySelectorAll('dialog[data-kb-checkin]')){
 const box=d.querySelector('[data-kb-guests]'),tpl=d.querySelector('template');let n=0;
 const addGuest=(pre={})=>{
  const i=n++,node=tpl.content.firstElementChild.cloneNode(true);
  node.querySelectorAll('[data-f]').forEach(el=>el.name='guests['+i+']['+el.dataset.f+']');
  node.querySelector('[data-file]').name='id_photo['+i+']';
  node.querySelector('legend').textContent=i?'Guest '+(i+1)+' · optional':'Lead guest';
  if(i)node.querySelectorAll('[required]').forEach(el=>el.required=false);
  if(pre.name)node.querySelector('[data-f=name]').value=pre.name;
  if(pre.phone)node.querySelector('[data-f=phone]').value=pre.phone;
  const nat=node.querySelector('[data-f=nationality]'),sync=()=>{const v=nat.value.trim().toLowerCase(),f=v!==''&&!['india','indian','in','ind'].includes(v);node.querySelector('.kbForeign').hidden=!f;node.querySelector('[data-f=passport_no]').required=f};
  nat.addEventListener('input',sync);sync();box.append(node);
 };
 if(!d.dataset.kbHasIds)addGuest(JSON.parse(d.dataset.kbLead||'{}'));
 d.querySelector('[data-kb-add-guest]').onclick=()=>addGuest();
 d.querySelector('form').addEventListener('submit',e=>{const f=e.currentTarget;if(f.dataset.sent){e.preventDefault();return}f.dataset.sent='1';f.querySelector('.kbPrimary').textContent='Checking in…'});
}
const kbReopen=new URLSearchParams(location.search).get('kbin');
if(kbReopen)document.getElementById('kbIn'+kbReopen.replace(/\D/g,''))?.showModal();
for(const f of document.querySelectorAll('form[data-kb-confirm]')) f.addEventListener('submit',e=>{if(!confirm(f.dataset.kbConfirm))e.preventDefault()});
const kbFilter=document.querySelector('[data-kb-filter]');
kbFilter?.addEventListener('input',()=>{
 const q=kbFilter.value.trim().toLowerCase();let shown=0;
 for(const s of document.querySelectorAll('#kbMenu .kbLinks section')){
  let any=false;
  for(const a of s.querySelectorAll('a,button')){const hit=!q||a.textContent.toLowerCase().includes(q)||s.querySelector('h3').textContent.toLowerCase().includes(q);a.hidden=!hit;any||=hit;if(hit)shown++}
  s.hidden=!any;
 }
 document.querySelector('[data-kb-none]').hidden=shown>0;
});
document.getElementById('kbMenu')?.addEventListener('close',()=>{if(kbFilter){kbFilter.value='';kbFilter.dispatchEvent(new Event('input'))}});
for(const b of document.querySelectorAll('#kbMenu [data-kb-book]')) b.addEventListener('click',()=>document.getElementById('kbMenu').close());
// Channels board: copy export links, open the legacy feed forms, show sync progress.
for(const b of document.querySelectorAll('[data-kc-copy]')) b.addEventListener('click',async()=>{
 try{await navigator.clipboard.writeText(b.dataset.kcCopy)}catch{const t=document.createElement('textarea');t.value=b.dataset.kcCopy;document.body.append(t);t.select();document.execCommand('copy');t.remove()}
 const was=b.textContent;b.textContent='Copied ✓';setTimeout(()=>b.textContent=was,1600);
});
for(const a of document.querySelectorAll('[data-kc-manage]')) a.addEventListener('click',e=>{const d=document.getElementById('kbManage');if(!d)return;e.preventDefault();d.open=true;d.scrollIntoView({behavior:'smooth',block:'start'})});
document.getElementById('syncBtn3')?.addEventListener('click',e=>{e.currentTarget.disabled=true;e.currentTarget.textContent='Syncing…'});
// Forms marked data-kb-via post to the original handlers (admin.php, frontdesk.php) unchanged and follow
// their redirect, then land back on Today with the handler's own message. Nothing on the server changes.
document.addEventListener('submit',async e=>{
 const f=e.target;
 if(!(f instanceof HTMLFormElement)||!f.matches('[data-kb-via]')||e.defaultPrevented)return;
 e.preventDefault();
 const date=(f.elements.date||f.elements.check_in)?.value||'',body=new FormData(f);
 if(e.submitter?.name)body.set(e.submitter.name,e.submitter.value);
 let res;
 try{res=await fetch(new URL(f.getAttribute('action'),location.href),{method:'POST',body,credentials:'same-origin'})}catch{HTMLFormElement.prototype.submit.call(f);return}
 const u=new URL(res.url),q=u.searchParams,msg=q.get('ok')||q.get('err')||q.get('flash')||'';
 const today=(extra='')=>'admin.php?'+(date?'date='+encodeURIComponent(date)+'&':'')+extra+'flash='+encodeURIComponent(msg);
 if(!res.redirected||!res.ok){document.open();document.write(await res.text());document.close();return}
 if(u.pathname.endsWith('/booking-documents.php'))location.assign(today().replace(encodeURIComponent(' You can now upload the guest ID / Aadhaar card.'),encodeURIComponent(' Guest ID is recorded at check-in.')));
 else if(u.pathname.endsWith('/frontdesk.php')&&msg)location.assign(today(q.get('checkin')?'kbin='+encodeURIComponent(q.get('checkin'))+'&':''));
 else if(u.pathname.endsWith('/admin.php')&&q.get('section')==='bookings'&&msg)location.assign(today());
 else location.assign(res.url);
});
// Custom bill sheet: line items with GST. Same arithmetic as computeBill() in bill-service.php, shown
// as a preview only; bill.php recomputes and validates on save.
const kbBill=document.getElementById('kbBill');
if(kbBill){
 const f=kbBill.querySelector('form'),box=kbBill.querySelector('[data-kb-lines]'),tpl=kbBill.querySelector('#kbBillLine'),kinds=JSON.parse(kbBill.dataset.kinds);
 const paise=v=>{const x=parseFloat(String(v).replace(/[,₹\s]/g,''));return isNaN(x)?0:Math.round(x*100)},rs=p=>'₹'+(p/100).toLocaleString('en-IN',{minimumFractionDigits:p%100?2:0,maximumFractionDigits:2});
 let n=0;
 const calc=()=>{
  const inclusive=f.elements.inclusive.checked;let exact=0,tax=0,lines=0;
  for(const row of box.children){
   const v=k=>row.querySelector('[data-f='+k+']').value,qty=parseFloat(v('qty'))||0,rate=paise(v('rate')),r=+v('gst');
   const gross=Math.round(qty*rate),taxable=inclusive?Math.round(gross*100/(100+r)):gross,t=inclusive?gross-taxable:Math.round(gross*r/100);
   row.querySelector('[data-kb-line-total]').textContent=rs(taxable+t);
   if(v('desc').trim()&&rate>0&&qty>0)lines++;
   exact+=taxable+t;tax+=t;
  }
  const grand=Math.round(exact/100)*100,btn=kbBill.querySelector('[data-kb-bill-submit]');
  kbBill.querySelector('[data-kb-bill-total]').innerHTML='<b>'+rs(grand)+'</b><small>'+(lines?'incl. '+rs(tax)+' GST · '+lines+' line'+(lines>1?'s':''):'Add a line with a description and rate')+'</small>';
  btn.disabled=!lines||!f.elements.guest_name.value.trim()||!!f.dataset.sent;
 };
 const addLine=(kind='')=>{
  const i=n++,node=tpl.content.firstElementChild.cloneNode(true),k=kinds[kind]||{label:'',sac:'',gst:18};
  node.querySelectorAll('[data-f]').forEach(el=>el.name='items['+i+']['+el.dataset.f+']');
  node.querySelector('[data-f=desc]').value=k.label;node.querySelector('[data-f=sac]').value=k.sac;node.querySelector('[data-f=gst]').value=String(k.gst);
  box.append(node);calc();node.querySelector(k.label?'[data-f=rate]':'[data-f=desc]').focus();
 };
 kbBill.addEventListener('click',e=>{
  const add=e.target.closest('[data-kb-line]'),rm=e.target.closest('[data-kb-remove]');
  if(add)addLine(add.dataset.kbLine);
  if(rm){rm.closest('fieldset').remove();calc()}
 });
 f.addEventListener('input',calc);f.addEventListener('change',calc);
 f.addEventListener('submit',e=>{calc();const btn=kbBill.querySelector('[data-kb-bill-submit]');if(btn.disabled||!f.reportValidity()){e.preventDefault();return}f.dataset.sent='1';btn.disabled=true;btn.textContent='Issuing…'});
 window.kbOpenBill=()=>{delete f.dataset.sent;kbBill.querySelector('[data-kb-bill-submit]').textContent='Issue bill →';if(!box.children.length)addLine('food');kbBill.showModal();f.elements.guest_name.focus();calc()};
 document.addEventListener('click',e=>{const a=e.target.closest('a[href="#kbBill"],[data-kb-bill]');if(!a)return;e.preventDefault();document.getElementById('kbMenu')?.close();kbOpenBill()});
}
// "All tools" on the stand-alone staff pages links here with #kbMenu: open the menu straight away.
if(location.hash==='#kbMenu'){const m=document.getElementById('kbMenu');if(m&&!m.open){m.showModal();history.replaceState(null,'',location.pathname+location.search)}}
// All bookings: Edit, PDF and Bill stay on the row; the other actions (WhatsApp, messages, payments,
// ID, cancel, delete) move into a "More" menu, so the row stays one line and nothing runs off the table.
// The same links and forms are moved, not copied, so they post exactly as before.
for(const cell of document.querySelectorAll('#bookingsTable tbody td:last-child')){
 const items=[...cell.children];if(items.length<5)continue;
 const more=document.createElement('details');more.className='kbMore';
 more.innerHTML='<summary class="btn btn-sm btn-grey" aria-label="More actions">More ▾</summary><div class="kbMoreList"></div>';
 const list=more.lastChild;
 for(const el of items.slice(3)){
  if(el.tagName==='A'){const t=el.getAttribute('title');if(t&&el.textContent.trim().length<=3)el.append(' '+t.replace(/\s*\(.*$/,''))}
  list.append(el);
 }
 cell.append(more);
}
document.addEventListener('click',e=>{for(const d of document.querySelectorAll('.kbMore[open]'))if(!d.contains(e.target))d.removeAttribute('open')});
// The table scrolls sideways, which would clip the menu: place it on the page next to its button.
document.addEventListener('toggle',e=>{const d=e.target;if(!d.classList?.contains('kbMore')||!d.open)return;
 const r=d.firstChild.getBoundingClientRect(),l=d.lastChild;l.style.visibility='hidden';
 requestAnimationFrame(()=>{const h=l.offsetHeight,w=l.offsetWidth;
  l.style.top=(r.bottom+4+h>innerHeight?Math.max(8,r.top-4-h):r.bottom+4)+'px';
  l.style.left=Math.max(8,Math.min(innerWidth-w-8,r.right-w))+'px';l.style.visibility=''})},true);
addEventListener('scroll',()=>{for(const d of document.querySelectorAll('.kbMore[open]'))d.removeAttribute('open')},{passive:true,capture:true});

// Reservation side sheet (Reservations and Calendar): any [data-kr-open] opens its <template>.
const krSheet=document.getElementById('krSheet');
if(krSheet){
 const body=krSheet.querySelector('.krSheetBody');
 const open=id=>{const t=document.getElementById(id);if(!t)return;body.replaceChildren(t.content.cloneNode(true));krSheet.showModal();body.scrollTop=0;history.replaceState(null,'',location.pathname+location.search+'#'+id)};
 document.addEventListener('click',e=>{const r=e.target.closest('[data-kr-open]');if(r&&!krSheet.contains(r)){e.preventDefault();open(r.dataset.krOpen)}});
 krSheet.querySelector('[data-kr-close]').addEventListener('click',()=>krSheet.close());
 krSheet.addEventListener('click',e=>{if(e.target===krSheet)krSheet.close()});
 krSheet.addEventListener('close',()=>{if(/^#krStay\d+$/.test(location.hash))history.replaceState(null,'',location.pathname+location.search)});
 // The legacy edit and details modals are page overlays: close the sheet so they are not hidden under it.
 body.addEventListener('click',e=>{if(e.target.closest('[onclick]:not(form *)'))krSheet.close()},true);
 if(/^#krStay\d+$/.test(location.hash))open(location.hash.slice(1));
}
// Reservations: search and status filter (chips on desktop, a select on phones).
const krSearch=document.getElementById('krSearch');
if(krSearch){
 const rows=[...document.querySelectorAll('.krRow[data-kr-open]')],sel=document.getElementById('krStage'),empty=document.querySelector('.krEmpty[hidden]');
 let stage='All';
 const apply=()=>{const t=krSearch.value.trim().toLowerCase();let n=0;
  for(const r of rows){const ok=(stage==='All'||r.dataset.state===stage||(stage==='To collect'&&r.dataset.owed))&&(!t||r.dataset.search.includes(t));r.hidden=!ok;if(ok)n++}
  if(empty)empty.hidden=n>0;
  const shown=document.querySelector('[data-kr-shown]');if(shown)shown.textContent=n;
  document.querySelectorAll('[data-kr-stage]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.krStage===stage)));if([...sel.options].some(o=>o.value===stage))sel.value=stage;};
 krSearch.addEventListener('input',apply);
 sel.addEventListener('change',()=>{stage=sel.value;apply()});
 document.querySelectorAll('[data-kr-stage]').forEach(b=>b.addEventListener('click',()=>{stage=b.dataset.krStage;apply()}));
 const qs=new URLSearchParams(location.search);if(qs.get('q')){krSearch.value=qs.get('q');apply()}if(qs.get('find')||qs.get('q'))krSearch.focus();
}
// Calendar: jump to a date, days shown and filter menus.
document.querySelectorAll('[data-kv-jump]').forEach(i=>i.addEventListener('change',()=>{if(/^\d{4}-\d{2}-\d{2}$/.test(i.value))location.href=i.dataset.kvJump.replaceAll('WS',i.value)}));
document.querySelectorAll('select[data-kv-go]').forEach(s=>s.addEventListener('change',()=>{location.href=s.value}));
// "Log Direct Booking" (the floating button and Ctrl+Shift+B) opens the New booking sheet. Arriving from the
// WhatsApp inbox with a guest's details still uses the legacy form, which links the conversation.
if(window.kbOpenBooking&&typeof window.openQuickBook==='function'){
 const legacyQuickBook=window.openQuickBook;
 window.openQuickBook=(...a)=>a.length&&a.some(Boolean)?legacyQuickBook(...a):kbOpenBooking({mode:'booking'});
 const fab=document.getElementById('fabBtn');
 if(fab){fab.title='New booking (Ctrl+Shift+B)';const s=fab.querySelector('span:not(.fab-shortcut)');if(s)s.textContent='New booking';for(const n of fab.childNodes)if(n.nodeType===3)n.textContent=n.textContent.replace('📞','＋');}
}
// Today: "Check in" from a reservation opens that guest's check-in sheet.
{const m=/^#kbIn(\d+)$/.exec(location.hash);if(m){document.getElementById('kbIn'+m[1])?.showModal();history.replaceState(null,'',location.pathname+location.search)}}
