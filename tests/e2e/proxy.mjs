import https from 'node:https';
import http from 'node:http';
import {readFileSync} from 'node:fs';
const root = process.argv[2];
https.createServer({
    key: readFileSync(root + '/key.pem'),
    cert: readFileSync(root + '/cert.pem')
}, (req, res) => {
    if (req.headers.host !== 'aypk.test:8443') {
        res.writeHead(400); res.end(); return;
    }
    const upstream = http.request({
        host: '127.0.0.1', port: 8089, path: req.url,
        method: req.method, headers: req.headers
    }, response => {
        res.writeHead(response.statusCode, response.headers);
        response.pipe(res);
    });
    upstream.on('error', () => {res.writeHead(502); res.end();});
    req.pipe(upstream);
}).listen(8443, '127.0.0.1');
