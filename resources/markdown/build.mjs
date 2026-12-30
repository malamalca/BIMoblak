import {build} from 'esbuild';
import {readFile, writeFile} from 'node:fs/promises';

const out = 'webroot/js/markdown';
await build({
    entryPoints: ['resources/markdown/viewer.mjs'],
    outfile: out + '/viewer.js',
    bundle: true, minify: true, platform: 'browser', target: 'es2022',
});
const licenses = [];
for (const name of ['markdown-it', 'linkify-it', 'entities', 'mdurl', 'punycode.js', 'uc.micro']) {
    const file = {'punycode.js': 'LICENSE-MIT.txt', 'uc.micro': 'LICENSE.txt'}[name] || 'LICENSE';
    licenses.push(name + '\n' + await readFile('node_modules/' + name + '/' + file, 'utf8'));
}
await writeFile(out + '/licenses.txt', licenses.join('\n'));
