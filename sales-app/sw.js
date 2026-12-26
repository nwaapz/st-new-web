const prefix='startech-sales-'+self.registration.scope
const version=prefix+'-14'
const files=['./','index.html','style.css','icons.js','app.js','offline.js','192.png','512.png','logo.webp','banner.webp','manifest.webmanifest','vazirmatn_bold.ttf','vazirmatn_extrabold.ttf']
const urls=new Set(files.map(f=>new URL(f,self.registration.scope).href))
self.oninstall=e=>e.waitUntil(caches.open(version).then(c=>c.addAll(files)).then(()=>self.skipWaiting()))
self.onactivate=e=>e.waitUntil(caches.keys().then(keys=>Promise.all(keys.filter(k=>k.startsWith(prefix)&&k!==version).map(k=>caches.delete(k)))).then(()=>self.clients.claim()))
self.onfetch=e=>{
 if(e.request.method==='GET'&&e.request.url.startsWith(self.registration.scope+'media/')){
  e.respondWith(caches.open('startech-photos-v1').then(async cache=>{
   const hit=await cache.match(e.request)
   if(hit&&e.request.cache!=='reload')return hit
   const result=await fetch(e.request)
   if(result.ok)await cache.put(e.request,result.clone()).catch(()=>{})
   return result
  }))
  return
 }
 if(e.request.method!=='GET'||!urls.has(e.request.url))return
 e.respondWith(caches.open(version).then(async cache=>{
  try{
   const r=await fetch(e.request)
   if(r.ok)await cache.put(e.request,r.clone())
   return r
  }catch{return cache.match(e.request)}
 }))
}

