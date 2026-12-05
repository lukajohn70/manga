import fs from 'fs';
import path from 'path';
import { execSync } from 'child_process';
import { fileURLToPath } from 'url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const appRoot = path.resolve(__dirname, '..');
const apiDir = path.join(appRoot, 'src', 'app', 'api');
const stashDir = path.join(appRoot, '.api-route-stash');

let stashed = false;
try {
  if (fs.existsSync(stashDir)) {
    throw new Error(`Stash directory already exists at ${stashDir}`);
  }
  if (fs.existsSync(apiDir)) {
    fs.renameSync(apiDir, stashDir);
    stashed = true;
  }

  execSync('npx next build', {
    cwd: appRoot,
    stdio: 'inherit',
    env: {
      ...process.env,
      STATIC_EXPORT: '1',
    },
  });
} finally {
  if (stashed && fs.existsSync(stashDir)) {
    fs.renameSync(stashDir, apiDir);
  }
}
