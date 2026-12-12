import { cp, mkdir, writeFile } from 'node:fs/promises';
import { join } from 'node:path';

const [version, repository, directory] = process.argv.slice(2);
const owner = repository?.split('/')[0]?.toLowerCase();

if (!owner || !directory || !/^\d+\.\d+\.\d+(?:-[a-zA-Z0-9.-]+)?$/.test(version ?? '')) {
  throw new Error('Usage: node scripts/package-frontend.mjs VERSION OWNER/REPOSITORY OUTPUT_DIRECTORY');
}

await mkdir(directory, { recursive: true });
await cp('public/dist', join(directory, 'dist'), { recursive: true });
await cp('LICENSE.TXT', join(directory, 'LICENSE'));
await writeFile(join(directory, 'package.json'), JSON.stringify({
  name: `@${owner}/phpback-assets`,
  version,
  description: 'Compiled JavaScript and CSS for PHPBack',
  license: 'GPL-3.0-only',
  repository: { type: 'git', url: `git+https://github.com/${repository}.git` },
  files: ['dist', 'LICENSE'],
  publishConfig: { registry: 'https://npm.pkg.github.com' },
}, null, 2) + '\n');
