import {build} from 'esbuild';
import {copyFile, mkdir} from 'node:fs/promises';
const out = 'webroot/js/ifc';
await mkdir(out, {recursive: true});
await build({
    entryPoints: ['resources/ifc/viewer.mjs', 'resources/ifc/clash-worker.mjs'],
    outdir: out, external: ['node:module'],
    bundle: true, minify: true, platform: 'browser', format: 'esm', target: 'es2022',
});
await copyFile('node_modules/web-ifc/web-ifc.wasm', out + '/web-ifc.wasm');
await copyFile('node_modules/manifold-3d/manifold.wasm', out + '/manifold.wasm');
for (const name of ['web-ifc','three','fflate','manifold-3d']) {
    await copyFile('node_modules/' + name + (name === 'web-ifc' ? '/LICENSE.md' : '/LICENSE'), out + '/' + name + '.txt');
}
