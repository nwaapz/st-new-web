const $ = s => document.querySelector(s)
const esc = x => String(x ?? '').replace(/[&<>"']/g,c=>'&#'+c.charCodeAt(0)+';')
const digits = s => s.replace(/[۰-۹٠-٩]/g,c=>c.charCodeAt(0)%16)
const date = s => s && !isNaN(Date.parse(s.slice(0,10))) ? new Date(s.slice(0,10)+'T12:00:00').toLocaleDateString('fa-IR') : esc(s)
const main = $('main')
const tabs = {
 home:['صفحه اصلی','house'],shop:['فروشگاه','store'],orders:['سفارش‌ها','shopping-cart'],
 cheques:['چک‌ها','banknote'],offers:['پیشنهادهای ویژه','badge-percent'],messages:['پیام‌ها','mail']
}
const titles = {cart:'سبد خرید',account:'حساب کاربری',product:'جزئیات محصول',order:'جزئیات سفارش',chat:'چت سفارش',cheque:'جزئیات چک'}
const statusText = {submitted:'در انتظار',accepted:'تأیید شده',rejected:'رد شده',cancelled:'لغو شده',paid:'پرداخت شده',shipped:'ارسال شده',received:'دریافت شده',lost:'مفقود',returned_to_origin:'برگشت به مبدأ',not_received:'دریافت نشده',payment_proof_sent:'مدارک پرداخت ارسال شد'}
const empty = '<div class="empty">موردی یافت نشد</div>'
let user, cart, cartKey, catalog, revision=0, timer, saving=false, filter={}
function notify(text){
 $('#notice').textContent=text
 clearTimeout(timer)
 timer=setTimeout(()=>$('#notice').textContent='',4000)
}
function session(next){
 revision++
 generation++
 syncJob=null
 catalogJob=null
 syncText=''
 user=next
 if(user)localStorage.setItem(PROFILE,JSON.stringify({id:user.id,username:user.username,display_name:user.display_name}))
 else localStorage.removeItem(PROFILE)
 catalog=null
 filter={}
 main.replaceChildren()
 $('#login').hidden=!!user
 $('#app').hidden=!user
 if(!user){
  history.replaceState(null,'',location.pathname)
  return
 }
 cartKey='startech-live:'+user.id
 cart=JSON.parse(localStorage.getItem(cartKey)||'{}')
 synchronize()
 render()
}
document.querySelectorAll('[data-icon]').forEach(el=>el.innerHTML=icons[el.dataset.icon])
$('#eye').onclick=()=>{
 const input=$('#auth').elements.password
 input.type=input.type==='text'?'password':'text'
 $('#eye').innerHTML=icons[input.type==='text'?'eye':'eye-off']
}
$('#auth').onsubmit=async e=>{
 e.preventDefault()
 const form=e.currentTarget
 const button=form.querySelector('.primary')
 button.disabled=true
 $('#error').textContent=''
 try{
  const data=await api('sales-auth-login.php',Object.fromEntries(new FormData(form)))
  localStorage.removeItem('startech-signout')
  navigator.storage?.persist?.().catch(()=>{})
  form.reset()
  if(form.elements.password.type==='text') $('#eye').click()
  session(data.user)
 }catch(err){$('#error').textContent=err.message}
 finally{button.disabled=false}
}
function navigation(page){
 const count=Object.values(cart).reduce((a,b)=>a+b,0)
 $('header b').textContent=count>99?'99+':count||''
 const links=count?{cart:['تکمیل سفارش','shopping-bag'],...tabs}:tabs
 $('nav').innerHTML=Object.entries(links).map(([key,[title,icon]])=>
  `<button data-go="${key}" class="${key===page?'active':''}">${icons[icon]}${title}</button>`).join('')
}
async function loadCatalog(){
 const [products,kits,cats,factories,models]=await Promise.all(
 catalogPaths.map(p=>api(p)))
 const all=[...products.items,...kits.items.map(k=>({...k,id:-k.id}))]
 return {all,byId:new Map(all.map(p=>[Number(p.id),p])),cats:cats.items,factories:factories.items,models:models.items}
}
const missingPhoto='<i class="missing">'+icons.store+'</i>'
main.addEventListener('error',e=>{
 if(e.target.matches('img'))e.target.outerHTML=missingPhoto
},true)
function photo(p,large=false){
 const src=p.display_image||p.image||p.banner_image
 if(!src)return missingPhoto
 const url=mediaURL(src)
 if(!url)return missingPhoto
 return `<img alt="" loading="lazy" class="${large?'hero':''}" src="${esc(url)}">`
}
function productCard(p,detail=false){
 const id=Number(p.id), qty=cart[id]||0
 const parts=(p.product_ids||[]).map(x=>catalog.byId.get(+x)).filter(Boolean)
 const info=`<span>${esc(p.name)}<small>شناسه ${esc(p.visual_id||Math.abs(id))}</small>
 <em>${esc(p.price_text||'قیمت تماس')}</em>
 <small>${p.pack_size?'تعداد در بسته ‌'+Number(p.pack_size):''}</small></span>`
 return `<article class="card">${detail?
 photo(p,true)+info+'<p>'+esc(p.description)+'</p>'+parts.map(x=>'<p>'+esc(x.name)+'</p>').join(''):
 `<button class="row" data-go="product/${id}">${photo(p)}${info}${p.banner==='new'?'جدید':p.banner==='off'?'تخفیف':''}</button>`}
 <div class="qty"><button data-change="-1" data-id="${id}" ${qty?'':'disabled'}>−</button>${qty}
 <button data-change="1" data-id="${id}" ${qty>=99||!p.orderable?'disabled':''}>+</button></div></article>`
}
function options(list,value,label){
 return '<option value="">'+label+'</option>'+list.map(p=>`<option value="${+p.id}" ${+p.id===+value?'selected':''}>${esc(p.name)}</option>`).join('')
}
function shop(){
 main.innerHTML=`<div class="row"><button id="filters" aria-label="فیلتر">${icons['sliders-horizontal']}</button>
 <input class="field" type="search" inputmode="numeric" placeholder="شناسه محصول" value="${esc(filter.q)}"></div>
 <div id="vehicles" ${filter.open?'':'hidden'}><select class="field" data-filter="factory">${options(catalog.factories,filter.factory,'همه سازندگان')}</select>
 <select class="field" data-filter="model">${options(catalog.models,filter.model,'همه خودروها')}</select></div>
 <div class="chips">${['همه','جدید','تخفیف'].map((t,i)=>`<button data-badge="${['','new','off'][i]}" class="${(filter.badge||'')===['','new','off'][i]?'active':''}">${t}</button>`).join('')}</div><section id="results"></section>`
 $('#filters').onclick=()=>{$('#vehicles').hidden=!(filter.open=!filter.open)}
 $('main input').oninput=e=>{filter.q=digits(e.target.value.trim());results()}
 main.onchange=e=>{filter[e.target.dataset.filter]=e.target.value;results()}
 results()
}
function results(){
 const {cat,q,badge,model,factory}=filter
 if(!cat&&!q&&!badge&&!model&&!factory&&!filter.all){
  $('#results').innerHTML='<button class="card" id="allProducts">همه محصولات</button>'+catalog.cats.map(c=>`<button class="card row" data-cat="${+c.id}">${photo(c)}<span>${esc(/^[?\s]+$/.test(c.name) ? "دسته‌ "+c.id : c.name)}</span>${icons['chevron-left']}</button>`).join('')||empty
  return
 }
 const vehicle=p=>p&&(!factory||+factory===+p.factory_id)&&(!model||[...(p.car_model_ids||[]),p.car_model_id].some(x=>+x===+model))
 const list=catalog.all.filter(p=>{
  const overrides=(p.car_model_categories||[]).filter(x=>!model||+x.car_model_id===+model)
  const categories=[...(model&&overrides.length?[]:[p.category_id,...(p.category_ids||[])]),...overrides.map(x=>x.category_id)]
  return (!cat||categories.some(x=>+x===+cat))&&(!q||String(p.visual_id||Math.abs(p.id)).includes(q))&&
   (!badge||p.banner===badge)&&(!(model||factory)||(p.id<0?p.product_ids.some(x=>vehicle(catalog.byId.get(+x))):vehicle(p)))
 })
 $('#results').innerHTML='<button data-cat="">بازگشت به دسته‌بندی‌ها</button>'+(list.map(p=>productCard(p)).join('')||empty)
}
function saveCart(){
 localStorage.setItem(cartKey,JSON.stringify(cart))
 navigation(route()[0])
}
function basket(){
 const ids=Object.keys(cart)
 main.innerHTML=ids.length?ids.map(id=>productCard(catalog.byId.get(+id)||{id,name:'محصول موجود نیست'})).join('')+
 '<button class="primary" id="submitOrder">ثبت سفارش</button>':'<p class="empty">سبد خرید خالی است</p>'
}
async function checkout(){
 if(saving||!confirm('این سفارش در سامانه اصلی استارتک ثبت می‌شود. ادامه می‌دهید؟'))return
 const items=Object.entries(cart).map(([id,quantity])=>({id:+id,name:catalog.byId.get(+id)?.name,quantity}))
 if(!items.length||items.some(x=>!catalog.byId.get(x.id)?.orderable))return notify('کالای ناموجود را از سبد حذف کنید')
 saving=true
 const key=cartKey+':pending'
 try{
  const snapshot=JSON.stringify(items)
  const last=JSON.parse(localStorage.getItem(key)||'{}')
  const uuid=last.snapshot===snapshot?last.uuid:crypto.randomUUID()
  localStorage.setItem(key,JSON.stringify({snapshot,uuid}))
  const {order}=await api('sales-orders.php',{items,client_order_uuid:uuid})
  localStorage.removeItem(key)
  cart={}
  saveCart()
  notify('سفارش ثبت شد '+order.public_code)
  location.hash='orders'
 }finally{saving=false}
}
function orders(list){
 main.innerHTML='<input class="field" placeholder="جستجوی کد سفارش"><select class="field">'+options([],null,'همه سفارش‌ها')+Object.entries(statusText).map(([v,t])=>`<option value="${v}">${t}</option>`).join('')+'</select><section></section>'
 function show(){
  const q=digits($('main input').value).toLowerCase(),status=$('main select').value
  $('main section').innerHTML=list.filter(o=>(!status||o.status===status)&&o.public_code.toLowerCase().includes(q)).map(o=>
   `<button class="card row" data-go="order/${+o.id}"><span>${esc(o.public_code)}<small>${date(o.created_at)}</small></span><em>${esc(statusText[o.status]||o.status)}</em>${icons['chevron-left']}</button>`).join('')||empty
 }
 $('main input').oninput=$('main select').onchange=show
 show()
}
function orderAmounts(p){
 const raw=digits(String(p.price_text||'')).replace(/[^0-9]/g,'')
 const unit=raw?BigInt(raw):null
 const quantity=Number(p.quantity), size=Number(p.pack_size)
 const packSize=Number.isSafeInteger(size)&&size>0?BigInt(size):null
 const count=Number.isSafeInteger(quantity)&&quantity>=0?BigInt(quantity):null
 const units=count===null?null:p.unit_type==='pack'?(packSize===null?null:count*packSize):count
 return {unit,packSize,count,units,pack:unit!==null&&packSize!==null?unit*packSize:null,
 subtotal:unit!==null&&units!==null?unit*units:null}
}
const orderMoney=n=>n===null?'—':n.toLocaleString('fa-IR')+' تومان'
const orderCount=n=>n===null?'نامشخص':n.toLocaleString('fa-IR')
function orderItem(p){
 const a=orderAmounts(p),isPack=p.unit_type==='pack'
 return `<div class="order-item"><div class="order-item-line">
 <strong><bdi dir="auto">${esc(p.name)}</bdi></strong>
 <span class="order-display-id" title="شناسه نمایشی"><bdi>${esc(p.visual_id||'—')}</bdi></span>
 <em><bdi>${orderMoney(a.unit)}</bdi><small>قیمت هر عدد</small></em></div>
 <div class="order-item-details">
 <span>مقدار سفارش</span><strong>${orderCount(a.count)} ${isPack?'بسته':'عدد'}</strong>
 ${isPack||a.packSize!==null?`<span>تعداد در هر بسته</span><strong>${orderCount(a.packSize)}${a.packSize!==null?' عدد':''}</strong>`:''}
 ${isPack?`<span>تعداد کل واحدها</span><strong>${orderCount(a.units)}${a.units!==null?' عدد':''}</strong>`:''}
 ${isPack||a.packSize!==null?`<span>قیمت هر بسته</span><strong>${orderMoney(a.pack)}</strong>`:''}
 <span>جمع این کالا</span><em>${orderMoney(a.subtotal)}</em>
 </div></div>`
}
function orderTotal(items){
 if(!items.length)return '—'
 const amounts=items.map(p=>orderAmounts(p).subtotal)
 return amounts.includes(null)?'—':orderMoney(amounts.reduce((sum,n)=>sum+n,0n))
}
function orderEvent(event){
 const actors={admin:'مدیریت',sales:'نماینده',client:'مشتری',system:'سیستم'}
 const time=String(event.created_at||'').match(/[T ](\d{2}:\d{2}(?::\d{2})?)/)?.[1]
 const description=String(event.message||'').trim()
 const actor=actors[event.actor]
 return `<div class="order-event"><strong>${esc(statusText[event.to_status]||event.to_status)}</strong>
 <p>${esc(description||'توضیحی برای این رویداد ثبت نشده است')}</p>
 <small>${date(event.created_at)}${time?' · <bdi>'+esc(time)+'</bdi>':''}${actor?' · '+actor:''}</small></div>`
}
function orderDetail(o){
 main.innerHTML=`<article class="card"><h3>${esc(o.public_code)}</h3>${date(o.created_at)}
 ${o.items.map(orderItem).join('')}
 <div class="order-total"><strong>جمع کل</strong><em>${orderTotal(o.items)}</em></div>
 <hr>${(o.events||[]).map(orderEvent).join('')}
 </article><button class="primary" data-go="chat/${+o.id}">چت سفارش</button><button id="repeat">تکرار سفارش</button>`
 $('#repeat').onclick=async()=>{
  const rev=revision
  try{
   const data=catalog||await loadCatalog()
   if(rev!==revision)return
   catalog=data
   let skipped=0
   for(const item of o.items){
    const id=+item.product_id
    if(!catalog.byId.get(id)?.orderable){skipped++;continue}
    cart[id]=Math.min(99,(cart[id]||0)+Number(item.quantity))
   }
   saveCart()
   if(skipped)notify('برخی کالاها موجود نیستند')
   location.hash='cart'
  }catch(e){notify(e.message)}
 }
}
function chequeDue(raw,now=new Date()){
 const match=String(raw||'').match(/^(\d{4})-(\d{2})-(\d{2})(?:$|[ T])/)
 if(!match)return {kind:'unknown',text:'تاریخ سررسید نامشخص'}
 const [year,month,day]=match.slice(1).map(Number)
 const due=Date.UTC(year,month-1,day),check=new Date(due)
 if(check.getUTCFullYear()!==year||check.getUTCMonth()!==month-1||check.getUTCDate()!==day)return {kind:'unknown',text:'تاریخ سررسید نامشخص'}
 const parts=Object.fromEntries(new Intl.DateTimeFormat('en-US',{timeZone:'Asia/Tehran',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(now).map(p=>[p.type,p.value]))
 const today=Date.UTC(+parts.year,+parts.month-1,+parts.day)
 const days=Math.round((due-today)/86400000)
 return {kind:days>0?'future':days<0?'past':'today',text:days>0?days.toLocaleString('fa-IR')+' روز تا سررسید':days<0?(-days).toLocaleString('fa-IR')+' روز از سررسید گذشته':'سررسید امروز'}
}
function chequeDueBadge(raw){
 const due=chequeDue(raw)
 return `<small class="cheque-due ${due.kind}" data-due="${esc(raw||'')}">${due.text}</small>`
}
function refreshChequeDays(){
 document.querySelectorAll('[data-due]').forEach(el=>{
  const due=chequeDue(el.dataset.due)
  el.className='cheque-due '+due.kind
  el.textContent=due.text
 })
}
setInterval(refreshChequeDays,60000)
document.addEventListener('visibilitychange',()=>{if(!document.hidden)refreshChequeDays()})
const persianCalendar=new Intl.DateTimeFormat('en-US-u-ca-persian',{timeZone:'UTC',year:'numeric',month:'numeric',day:'numeric'})
function persianParts(day){
 return Object.fromEntries(persianCalendar.formatToParts(new Date(day)).filter(p=>['year','month','day'].includes(p.type)).map(p=>[p.type,Number(p.value)]))
}
function monthStart(day){return day-(persianParts(day).day-1)*86400000}
function chequeDaySummary(list,selected){
 if(!selected)return '<div class="calendar-total">برای نمایش جمع مبلغ، یک روز انتخاب کنید.</div>'
 const items=list.filter(c=>String(c.due_on||'').slice(0,10)===selected)
 let total=0n,missing=0
 for(const item of items){
  const raw=digits(String(item.amount_text||'')).replace(/تومان/g,'').replace(/[\s,٬]/g,'')
  if(!/^[0-9]+$/.test(raw)){missing++;continue}
  total+=BigInt(raw)
 }
 return `<div class="calendar-total" role="status"><small>${date(selected)} · ${items.length.toLocaleString('fa-IR')} چک</small><strong>جمع مبلغ چک‌ها</strong><em>${missing?'نامشخص':orderMoney(total)}</em>${missing?'<small>مبلغ '+missing.toLocaleString('fa-IR')+' چک ثبت نشده یا نامعتبر است.</small>':''}</div>`
}
function chequeMonthSummary(list,start){
 const end=monthStart(start+32*86400000)
 const items=list.filter(c=>{
  const key=String(c.due_on||'').slice(0,10)
  const day=Date.parse(key+'T00:00:00Z')
  return Number.isFinite(day)&&day>=start&&day<end
 })
 let total=0n,missing=0
 for(const item of items){
  const raw=digits(String(item.amount_text||'')).replace(/تومان/g,'').replace(/[\s,٬]/g,'')
  if(!/^[0-9]+$/.test(raw)){missing++;continue}
  total+=BigInt(raw)
 }
 return `<div class="calendar-total month-total" role="status"><small>${items.length.toLocaleString('fa-IR')} چک در این ماه</small><strong>جمع مبلغ چک‌های ماه</strong><em>${missing?'نامشخص':orderMoney(total)}</em>${missing?'<small>مبلغ '+missing.toLocaleString('fa-IR')+' چک ثبت نشده یا نامعتبر است.</small>':''}</div>`
}
function openChequeCalendar(list,selected,onSelect){
 const todayParts=Object.fromEntries(new Intl.DateTimeFormat('en-US',{timeZone:'Asia/Tehran',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date()).map(p=>[p.type,p.value]))
 const today=todayParts.year+'-'+todayParts.month+'-'+todayParts.day
 let start=monthStart(Date.parse((selected||today)+'T00:00:00Z'))
 const due=new Map()
 list.forEach(c=>{const key=String(c.due_on||'').slice(0,10);due.set(key,(due.get(key)||0)+1)})
 const dialog=document.createElement('dialog')
 dialog.className='cheque-calendar'
 dialog.setAttribute('aria-label','تقویم سررسید چک‌ها')
 document.body.append(dialog)
 const iso=day=>new Date(day).toISOString().slice(0,10)
 function draw(){
  const month=persianParts(start),cells=[]
  for(let n=0;n<(new Date(start).getUTCDay()+1)%7;n++)cells.push('<span></span>')
  for(let day=start;persianParts(day).month===month.month;day+=86400000){
   const key=iso(day),count=due.get(key)||0
   cells.push(`<button type="button" data-day="${key}" class="${count?'has-cheques ':''}${key===selected?'selected ':''}${key===today?'is-today':''}" aria-pressed="${key===selected}" aria-label="${esc(date(key))}${count?'، '+count+' چک':''}">${persianParts(day).day.toLocaleString('fa-IR')}${count?'<small class="calendar-cheque"><span aria-hidden="true">'+icons.banknote+'</span>'+count.toLocaleString('fa-IR')+'</small>':''}</button>`)
  }
  dialog.innerHTML=`<h3>تقویم سررسید چک‌ها</h3><div class="row calendar-month-nav"><button data-month="-1" aria-label="ماه قبل"><span aria-hidden="true">›</span>ماه قبل</button><strong>${new Intl.DateTimeFormat('fa-IR',{timeZone:'UTC',month:'long',year:'numeric'}).format(new Date(start))}</strong><button data-month="1" aria-label="ماه بعد">ماه بعد<span aria-hidden="true">‹</span></button></div><div class="calendar-grid">${['ش','ی','د','س','چ','پ','ج'].map(d=>'<small>'+d+'</small>').join('')}${cells.join('')}</div>${chequeMonthSummary(list,start)}${chequeDaySummary(list,selected)}<small>روزهای رنگی دارای چک هستند؛ عدد کوچک تعداد چک‌هاست.</small><div class="row"><button data-today>امروز</button><button data-clear>حذف فیلتر تاریخ</button><button data-close>بستن</button></div>`
 }
 dialog.onclick=e=>{
  const b=e.target.closest('button')
  if(!b)return
  if(b.dataset.month){start=monthStart(start+(b.dataset.month==='1'?32:-1)*86400000);draw()}
  else if('today' in b.dataset){start=monthStart(Date.parse(today+'T00:00:00Z'));draw()}
  else if('day' in b.dataset){selected=b.dataset.day;onSelect(selected);draw();dialog.querySelector('[data-day="'+selected+'"]').focus()}
  else if('clear' in b.dataset){selected='';onSelect('');draw()}
  else if('close' in b.dataset)dialog.close()
 }
 dialog.addEventListener('close',()=>dialog.remove(),{once:true})
 draw()
 dialog.showModal()
}
function cheques(list,id){
 const state=c=>c.bank_result==='funded'||c.workflow_status==='cleared'?'وصول':c.bank_result==='bounced'||['returned','bounced'].includes(c.workflow_status)?'برگشتی':'در انتظار'
 if(id){
  const c=list.find(c=>+c.id===id)
  main.innerHTML=c?`<article class="card"><h3>${esc(c.amount_text)} · ${state(c)}</h3>${chequeDueBadge(c.due_on)}${Object.entries({'شماره چک':c.serial,'شناسه صیادی':c.sayad_id,'بانک':c.bank_name,'سفارش':c.order_public_code,'سررسید':date(c.due_on),'توضیحات':c.notes}).map(([k,v])=>'<p>'+k+' ‌ '+esc(v||'—')+'</p>').join('')}</article>`:empty
  return
 }
 const dates=[...new Set(list.map(c=>c.due_on).filter(Boolean))].sort()
 main.innerHTML='<button class="field" id="chequeCalendar">تقویم سررسید چک‌ها</button><select class="field"><option value="">همه سررسیدها</option>'+dates.map(d=>`<option value="${esc(d)}">${date(d)}</option>`).join('')+'</select><div class="chips"></div><section></section>'
 function show(s='همه'){
  $('.chips').innerHTML=['همه','در انتظار','وصول','برگشتی'].map(t=>`<button class="${s===t?'active':''}">${t}</button>`).join('')
  const due=$('main select').value
  $('main section').innerHTML=list.filter(c=>(!due||due===c.due_on)&&(s==='همه'||state(c)===s)).map(c=>`<button class="card row" data-go="cheque/${+c.id}"><span>${esc(c.amount_text)}<small>سررسید ‌ ${date(c.due_on)}</small>${chequeDueBadge(c.due_on)}</span><em>${state(c)}</em></button>`).join('')||empty
 }
 $('.chips').onclick=e=>{if(e.target.matches('button'))show(e.target.textContent)}
 $('#chequeCalendar').onclick=()=>openChequeCalendar(list,$('main select').value,day=>{
  const select=$('main select')
  if(day&&![...select.options].some(o=>o.value===day))select.add(new Option(date(day),day))
  select.value=day
  show($('.chips .active').textContent)
 })
 $('main select').onchange=()=>show($('.chips .active').textContent)
 show()
}
function chat(list,id){
 main.innerHTML=(list.map(m=>`<article class="card ${m.actor==='sales'?'mine':''}"><small>${esc(m.sender_name)} · ${date(m.created_at)}</small>${esc(m.body)}${!id&&m.order_id?`<button data-go="chat/${+m.order_id}">چت سفارش</button>`:''}</article>`).join('')||empty)+
 '<form class="composer"><input class="field" name="body" required placeholder="پیام"><button class="primary">ارسال</button></form>'
 main.scrollTop=main.scrollHeight
 $('.composer').onsubmit=async e=>{
  e.preventDefault()
  const form=e.currentTarget,body=form.elements.body.value.trim()
  if(!body)return
  form.querySelector('button').disabled=true
  try{
   await api(id?'sales-order-messages.php':'sales-direct-messages.php',id?{order_id:id,body}:{body})
   if(form.isConnected)render()
  }catch(err){notify(err.message);form.querySelector('button').disabled=false}
 }
}
function route(){
 const [name,num]=location.hash.slice(1).split('/')
 return [Object.hasOwn(tabs,name)||Object.hasOwn(titles,name)?name:'home',Number(num)||0]
}
async function render(){
 if(!user)return
 const rev=++revision,[page,id]=route()
 const parent={order:'orders',chat:'order/'+id,cheque:'cheques',product:'shop',cart:'shop',account:'home'}[page]
 navigation(page)
 $('#title').innerHTML=(parent?`<button data-go="${parent}" aria-label="بازگشت">${icons['chevron-right']}</button>`:'')+(titles[page]||tabs[page][0])
 main.onchange=null
 main.scrollTop=0
 main.innerHTML='<p class="empty">در حال دریافت اطلاعات…</p>'
 try{
  if(['cart','shop','product'].includes(page)&&!catalog){
   const data=await (catalogJob||loadCatalog())
   if(rev!==revision)return
   catalog=data
  }
  const path={orders:'sales-orders.php',order:'sales-orders.php?id='+id,cheques:'sales-cheques.php',cheque:'sales-cheques.php',messages:'sales-direct-messages.php?timeline=1',chat:'sales-order-messages.php?order_id='+id}[page]
  const data=path?await api(path):null
  if(rev!==revision)return
  switch(page){
   case 'home':main.innerHTML='<button class="primary" data-go="shop">فروشگاه</button><p class="empty" id="sync"></p><button id="update">به‌روزرسانی اطلاعات</button>';statusLine();break
   case 'account':main.innerHTML='<div class="card">'+esc(user.display_name||user.username)+'</div><button id="logout">خروج از حساب</button>';break
   case 'shop':shop();break
   case 'product':main.innerHTML=catalog.byId.has(id)?productCard(catalog.byId.get(id),true):empty;break
   case 'cart':basket();break
   case 'orders':orders(data.orders);break
   case 'order':orderDetail(data.order);break
   case 'cheques':case 'cheque':cheques(data.cheques,id);break
   case 'chat':case 'messages':chat(data.messages,page==='chat'?id:0);break
   case 'offers':{
    const [a,b]=await Promise.all([api('sales-festival.php'),api('sales-flash-deals.php')])
    if(rev===revision)main.innerHTML=[...a.festivals,...b.offers].map(x=>`<article class="card">${photo(x,true)}<h3>${esc(x.title||x.product_name||x.name)}</h3>${esc(x.description||x.price_text)}</article>`).join('')||empty
   }
  }
 }catch(e){
  if(rev===revision) main.innerHTML=`<div class="empty">${esc(e.message)}<button id="retry">تلاش دوباره</button></div>`
 }
}
$('#app').onclick=async e=>{
 const b=e.target.closest('button')
 if(!b||saving)return
 const d=b.dataset
 try{
  if(d.go){
   if(d.go==='shop'&&route()[0]==='shop')filter={}
   if(location.hash==='#'+d.go)render()
   else location.hash=d.go
  }else if(b.id==='allProducts'){filter.all=true;results()}
  else if('cat' in d){filter=d.cat?{...filter,cat:d.cat}:{};shop()}
  else if('badge' in d){filter.badge=d.badge;shop()}
  else if(d.change){
   const id=d.id,qty=(cart[id]||0)+Number(d.change)
   if(qty>0)cart[id]=qty
   else delete cart[id]
   saveCart()
   if(route()[0]==='cart')basket()
   else b.closest('article').outerHTML=productCard(catalog.byId.get(+id),route()[0]==='product')
  }else if(b.id==='submitOrder')await checkout()
  else if(b.id==='retry')render()
  else if(b.id==='logout')await logout()
  else if(b.id==='update')await synchronize(true)
 }catch(err){notify(err.message)}
}
window.onhashchange=render
if('serviceWorker' in navigator)navigator.serviceWorker.register('./sw.js')
start()

