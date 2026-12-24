import http from 'node:http';
import fs from 'node:fs/promises';
import path from 'node:path';
const root = path.resolve(import.meta.dirname, '../dist');
const types = {'.html':'text/html; charset=utf-8','.css':'text/css; charset=utf-8','.js':'text/javascript; charset=utf-8','.mjs':'text/javascript; charset=utf-8','.webp':'image/webp','.jpg':'image/jpeg','.png':'image/png','.json':'application/json; charset=utf-8'};
const port = 8091;
http.createServer(async (req,res)=>{
  try {
    if (!['GET','HEAD'].includes(req.method)) {res.writeHead(405,{'Allow':'GET, HEAD'});return res.end();}
    const url = new URL(req.url,'http://127.0.0.1');
    const pathname = decodeURIComponent(url.pathname);
    if (pathname.includes('\\') || pathname.includes('\0')) throw Error('Invalid URL');
    let file = path.resolve(root,'.'+pathname);
    if (file!==root && !file.startsWith(root+path.sep)) throw Error('Outside webroot');
    let stat = await fs.stat(file);
    if (stat.isDirectory()) file=path.join(file,'index.html');
    const content=await fs.readFile(file);
    res.writeHead(200,{'Content-Type':types[path.extname(file)]||'application/octet-stream','Cache-Control':'no-store','X-Content-Type-Options':'nosniff'});
    res.end(req.method==='HEAD'?undefined:content);
  } catch {
    res.writeHead(404,{'Content-Type':'text/html; charset=utf-8'});
    res.end('<h1>Pagina niet gevonden</h1><a href="/">Naar de homepage</a>');
  }
}).listen(port,'127.0.0.1',()=>console.log('3DTilesNederland preview: http://127.0.0.1:'+port));
