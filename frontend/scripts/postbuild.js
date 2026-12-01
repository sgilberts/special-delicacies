import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const distDir = path.resolve(__dirname, '../dist');
const indexHtml = path.join(distDir, 'index.html');

if (fs.existsSync(indexHtml)) {
  // Apache fallback for the built SPA. The matching rules for ServBay's Nginx
  // site live in frontend/deploy/nginx/spa-fallback.conf.
  const apacheRules = [
    'Options -MultiViews',
    'DirectoryIndex index.html',
    'RewriteEngine On',
    '',
    '# Real files and directories (bundles, images, fonts) are served as-is.',
    'RewriteCond %{REQUEST_FILENAME} -f [OR]',
    'RewriteCond %{REQUEST_FILENAME} -d',
    'RewriteRule ^ - [L]',
    '',
    '# A missing static asset stays a genuine 404 instead of the SPA document.',
    'RewriteRule \.[A-Za-z0-9]{1,10}$ - [R=404,L]',
    '',
    '# Every other path is a client-side route: serve index.html in place so the',
    '# requested URL, query string and fragment are preserved.',
    'RewriteRule ^ index.html [L]',
    '',
  ].join('\n');

  fs.writeFileSync(path.join(distDir, '.htaccess'), apacheRules);
  console.log('Postbuild: SPA fallback .htaccess written to dist/.');
} else {
  console.error('Postbuild: dist/index.html not found; no fallback configuration written.');
  process.exitCode = 1;
}
