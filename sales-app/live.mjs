import {createServer} from 'node:http'
import {readFile} from 'node:fs/promises'

const host='127.0.0.1:8088', origin='http://'+host
const root='/test2/sales-app/', base='https://startechgroup.ir/test2/'
const reads=new Set(['sales-auth-me','categories','products','factories','car-models','product-series-catalog','sales-orders','sales-cheques','sales-festival','sales-flash-deals','sales-direct-messages','sales-order-messages'])
const writes=new Set(['sales-auth-login','sales-auth-logout','sales-orders','sales-direct-messages','sales-order-messages'])
const types={html:'text/html; charset=utf-8',css:'text/css',js:'text/javascript',webmanifest:'application/manifest+json',png:'image/png',webp:'image/webp',ttf:'font/ttf'}
const files=new Set(['index.html','style.css','app.js','icons.js','offline.js','sw.js','manifest.webmanifest','logo.webp','banner.webp','192.png','512.png','vazirmatn_bold.ttf','vazirmatn_extrabold.ttf'])

async function forward(req,res,name,query){
 const cookies=Object.fromEntries((req.headers.cookie||'').split(/; */).map(c=>c.split('=')))
 let sid=/^[a-zA-Z0-9,-]{10,128}$/.test(cookies.stSession)?cookies.stSession:''
 let token=/^[a-f0-9]{64}$/.test(cookies.stDevice)?cookies.stDevice:''
 const set=new Map()
 function cookie(key,value,days){
  set.set(key,key+'='+value+'; Path='+root+'live/; HttpOnly; SameSite=Strict; Max-Age='+(value?days*86400:0))
  res.setHeader('Set-Cookie',[...set.values()])
 }
 async function call(endpoint,body,search=''){
  const r=await fetch(base+'api/'+endpoint+'.php'+search,{
   method:body?'POST':'GET',redirect:'error',signal:AbortSignal.timeout(30000),
   headers:{Accept:'application/json',...(sid?{Cookie:'STARTECHSALESSESSID='+sid}:{}),...(body?{'Content-Type':'application/json'}:{})},
   body:body?JSON.stringify(body):undefined
  })
  for(const line of r.headers.getSetCookie()){
   const match=line.match(/^STARTECHSALESSESSID=([a-zA-Z0-9,-]*);/)
   if(match)cookie('stSession',sid=match[1],30)
  }
  return {status:r.status,data:await r.json()}
 }
 let body
 if(req.method==='POST'){
  let raw=''
  req.setEncoding('utf8')
  for await(const chunk of req){
   raw+=chunk
   if(raw.length>524288)return res.writeHead(413).end()
  }
  body=JSON.parse(raw)
  if(!body||typeof body!=='object')return res.writeHead(400).end()
 }
 const device=(action,extra)=>call('sales-auth-device',{action,...extra})
 const me=name==='sales-auth-me', login=name==='sales-auth-login'
 if(name==='sales-auth-logout'){
  cookie('stSession','',0)
  cookie('stDevice','',0)
  try{
   if(token)await device('revoke',{device_token:token})
   await call(name,{})
  }finally{cookie('stSession','',0)}
  return res.end('{"ok":true}')
 }
 let result=await call(name,body,query)
 if(!login&&token&&(result.status===401||(me&&result.data.authenticated===false))){
  const refresh=await device('refresh',{device_token:token})
  if(refresh.data.authenticated){
   result=me?refresh:await call(name,body,query)
  }else if(refresh.data.authenticated===false)cookie('stDevice',token='',0)
  else result=refresh
 }
 if((login||me)&&result.data.user&&(login||!token)){
  if(login)cookie('stDevice','',0)
  const issued=await device('issue',{replace_token:token}).catch(()=>null)
  if(issued?.data.device_token)cookie('stDevice',issued.data.device_token,400)
 }
 res.writeHead(result.status).end(JSON.stringify(result.data))
}
createServer(async(req,res)=>{
 res.setHeader('Cache-Control','no-store')
 res.setHeader('X-Content-Type-Options','nosniff')
 res.setHeader('Content-Security-Policy',"default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'")
 try{
  if(req.headers.host!==host)return res.writeHead(403).end()
  const url=new URL(req.url,origin)
  if(url.pathname==='/'||url.pathname===root.slice(0,-1))return res.writeHead(302,{Location:root}).end()
  if(!url.pathname.startsWith(root))return res.writeHead(404).end()
  const path=url.pathname.slice(root.length)||'index.html'
  if(req.method==='GET'&&files.has(path)){
   res.setHeader('Content-Type',types[path.split('.').pop()])
   return res.end(await readFile(new URL(path,import.meta.url)))
  }
  if(req.method==='GET'&&/^media\/(uploads|images)\/[\w%./-]+\.(png|jpe?g|webp|gif|avif)$/i.test(path)){
   const target=new URL(path.slice(6),base)
   if(!target.href.startsWith(base+'uploads/')&&!target.href.startsWith(base+'images/'))return res.writeHead(403).end()
   const r=await fetch(target,{redirect:'error',signal:AbortSignal.timeout(30000)})
   const type=r.headers.get('content-type')||''
   if(!r.ok||!/^image\/(png|jpeg|webp|gif|avif)/i.test(type))return res.writeHead(404).end()
   const bytes=await r.arrayBuffer()
   return res.writeHead(200,{'Content-Type':type}).end(Buffer.from(bytes))
  }
  const name=path.match(/^live\/([a-z-]+)\.php$/)?.[1]
  if(req.headers['x-startech-app']!=='sales'||(req.method==='POST'&&req.headers.origin!==origin))return res.writeHead(403).end()
  if(!(req.method==='GET'?reads:req.method==='POST'?writes:new Set()).has(name))return res.writeHead(404).end()
  res.setHeader('Content-Type','application/json; charset=utf-8')
  await forward(req,res,name,url.search)
 }catch{
  if(!res.headersSent)res.writeHead(502,{'Content-Type':'application/json'})
  res.end('{"error":"ارتباط با سرور استارتک برقرار نشد"}')
 }
}).listen(8088,'127.0.0.1',()=>console.log(origin+root))
