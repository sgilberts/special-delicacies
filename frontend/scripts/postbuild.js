import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const distDir = path.resolve(__dirname, '../dist');
const indexHtml = path.join(distDir, 'index.html');
const manifestPath = path.resolve(__dirname, '../spa-routes.json');

if (fs.existsSync(indexHtml)) {
  // The fallback list lives in spa-routes.json so a new page cannot be added to
  // App.tsx without it being reachable on a static host. tests/routing.test.mjs
  // fails when the manifest and the router drift apart.
  const manifest = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
  const staticRoutes = manifest.static ?? [];

  // Apache: serve real files/directories, never answer API requests with the
  // SPA shell, and fall back to index.html for every other frontend route.
  const apacheRules = [
    'Options -MultiViews',
    'RewriteEngine On',
    'RewriteCond %{REQUEST_FILENAME} -f [OR]',
    'RewriteCond %{REQUEST_FILENAME} -d',
    'RewriteRule ^ - [L]',
    'RewriteRule ^api(/|$) - [L]',
    'RewriteRule ^table/([a-fA-F0-9]{64})/?$ table/index.html?token=$1 [QSA,L]',
    'RewriteRule ^ index.html [L]',
    '',
  ].join('\n');
  fs.writeFileSync(path.join(distDir, '.htaccess'), apacheRules);

  for (const route of staticRoutes) {
    const routeDir = path.join(distDir, route);
    if (!fs.existsSync(routeDir)) {
      fs.mkdirSync(routeDir, { recursive: true });
    }
    fs.copyFileSync(indexHtml, path.join(routeDir, 'index.html'));
  }

  // Servers that support a custom 404 document get the SPA shell, which then
  // routes dynamic detail URLs (/admin/... only exists as a parameter route).
  fs.copyFileSync(indexHtml, path.join(distDir, '404.html'));
  console.log(`Postbuild: ${staticRoutes.length} static route fallbacks, 404.html and .htaccess generated successfully.`);
}
