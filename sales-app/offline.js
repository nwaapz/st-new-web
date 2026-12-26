const PUBLIC_CACHE='startech-catalog-v1'
const ACCOUNT_CACHE='startech-account-v1'
const IMAGE_CACHE='startech-photos-v1'
const PROFILE='startech-live-profile'
const catalogPaths=['products.php?catalog=1','product-series-catalog.php','categories.php','factories.php','car-models.php?all=1']
let catalogJob, generation=0, syncJob, syncText='', offline=false
const mediaURL=src=>{
 if(!src)return ''
 const url=new URL(src.replace(/^\/?(test2\/)?/,'').replace(/^http:/,'https:'),'https://startechgroup.ir/test2/')
 if(url.origin!=='https://startechgroup.ir'||!/^\/(test2\/)?(uploads|images)\/.+\.(png|jpe?g|webp|gif|avif)$/i.test(url.pathname))return ''
 return './media/'+url.pathname.replace(/^\/(test2\/)?/,'')+url.search
}
function statusLine(){
 const el=$('#sync')
 if(el)el.textContent=(!navigator.onLine||offline?'آفلاین · ':'')+syncText
}
async function api(path,body){
 const owner=user?.id, run=generation
 const isPublic=catalogPaths.includes(path)
 const canCache=!body&&owner&&!path.startsWith('sales-auth-')
 const key=new URL('./saved/'+(isPublic?'catalog':owner)+'/'+path,location.href).href
 const cache=canCache?await caches.open(isPublic?PUBLIC_CACHE:ACCOUNT_CACHE).catch(()=>null):null
 let response
 try{
  response=await fetch('./live/'+path,{cache:'no-store',headers:{'X-Startech-App':'sales','Content-Type':'application/json'},
   ...(body?{method:'POST',body:JSON.stringify(body)}:{})})
  if(response.status>=500)throw Error('ارتباط با سرور برقرار نشد')
 }catch(err){
  offline=true
  statusLine()
  const saved=await cache?.match(key)
  if(saved)return saved.json()
  throw Error('اتصال به سرور برقرار نیست')
 }
 if(run!==generation)throw Error('حساب تغییر کرده است')
 if(response.status===401&&user)session(null)
 const data=await response.json()
 if(!response.ok||data.ok===false)throw Error(data.error||'خطا در دریافت اطلاعات')
 if(cache)await cache.put(key,new Response(JSON.stringify(data))).catch(()=>notify('فضای ذخیره‌سازی کافی نیست'))
 return data
}
function imageList(data,urls){
 if(typeof data==='string'&&/\.(png|jpe?g|webp|avif|gif)(\?|$)/i.test(data)){
  try{const src=mediaURL(data);if(src)urls.add(src)}catch{}
 }else if(data&&typeof data==='object')Object.values(data).forEach(x=>imageList(x,urls))
}
async function synchronize(refreshImages=false){
 if(syncJob)return syncJob
 const run=generation
 offline=!navigator.onLine
 const progress=text=>{if(run===generation){syncText=text;statusLine()}}
 progress('دریافت فهرست کالاها…')
 syncJob=(async()=>{
  catalogJob=loadCatalog()
  const data=await catalogJob
  if(run!==generation)return
  catalog=data
  const urls=new Set()
  imageList(data,urls)
  progress(data.all.length+' کالا و مجموعه')
  const extra=await Promise.allSettled(['sales-orders.php','sales-cheques.php','sales-festival.php','sales-flash-deals.php'].map(path=>api(path)))
  if(run!==generation)return
  extra.forEach(r=>imageList(r.value,urls))
  const images=await caches.open(IMAGE_CACHE)
  let done=0,failed=0
  const queue=[...urls]
  async function worker(){
   while(queue.length&&run===generation){
    const src=queue.shift()
    try{
     if(refreshImages||!await images.match(src)){
      if(!navigator.onLine)throw Error()
      const res=await fetch(src,{cache:refreshImages?'reload':'default'})
      if(!res.ok||!res.headers.get('Content-Type')?.startsWith('image/'))throw Error()
      if(run!==generation)return
      await images.put(src,res)
     }
     done++
    }catch{failed++}
    progress('تصاویر ‌'+done+' از '+urls.size)
   }
  }
  await Promise.all(Array.from({length:4},worker))
  const partial=failed||extra.some(r=>r.status==='rejected')
  progress(data.all.length+' کالا و مجموعه · '+done+' تصویر'+(partial?' · دریافت ناقص':''))
 })().catch(err=>progress(err.message)).finally(()=>{if(run===generation){syncJob=null;catalogJob=null}})
 return syncJob
}
async function logout(){
 const oldKey=cartKey
 localStorage.setItem('startech-signout','1')
 session(null)
 localStorage.removeItem(oldKey)
 localStorage.removeItem(oldKey+':pending')
 $('#auth .primary').disabled=true
 try{
  await Promise.all([ACCOUNT_CACHE,IMAGE_CACHE,PUBLIC_CACHE].map(name=>caches.delete(name)))
  await api('sales-auth-logout.php',{})
  localStorage.removeItem('startech-signout')
 }catch{notify('خروج محلی انجام شد؛ برای تکمیل خروج آنلاین شوید')}
 finally{$('#auth .primary').disabled=false}
}
async function start(){
 try{
  if(localStorage.getItem('startech-signout')){
   await api('sales-auth-logout.php',{})
   localStorage.removeItem('startech-signout')
   return
  }
  const data=await api('sales-auth-me.php')
  session(data.user)
 }catch{
  const previous=localStorage.getItem(PROFILE)
  if(previous&&offline&&!localStorage.getItem('startech-signout'))session(JSON.parse(previous))
  else $('#error').textContent='برای ورود، اتصال به سرور را بررسی کنید'
 }finally{$('#auth .primary').disabled=false}
}
window.addEventListener('offline',()=>{offline=true;statusLine()})
window.addEventListener('online',async()=>{
 if(!user)return
 try{
  const {user:current}=await api('sales-auth-me.php')
  if(current?.id!==user?.id)return session(current)
  await synchronize()
  if(['shop','cart','product'].includes(route()[0]))render()
 }catch{statusLine()}
})
window.addEventListener('storage',e=>{
 if(e.key===PROFILE&&JSON.parse(e.newValue||'null')?.id!==user?.id){
  if(e.newValue)location.reload()
  else session(null)
 }
 if(user&&e.key===cartKey){cart=JSON.parse(e.newValue||'{}');render()}
})
