import { mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { applicationDefault, initializeApp } from 'firebase-admin/app';
import { getAuth } from 'firebase-admin/auth';

function readOption(name) {
  const index = process.argv.indexOf(name);
  if (index === -1) {
    return undefined;
  }

  const value = process.argv[index + 1];
  if (!value || value.startsWith('--')) {
    throw new Error(`Missing value for ${name}.`);
  }

  return value;
}

async function main() {
  if (process.argv.includes('--help')) {
    console.log('Usage: node export-auth-users.mjs --project PROJECT_ID --output FILE');
    return;
  }

  const projectId = readOption('--project');
  const outputPath = readOption('--output');
  if (!projectId || !outputPath) {
    throw new Error('Both --project and --output are required.');
  }

  const absoluteOutputPath = path.resolve(outputPath);
  await mkdir(path.dirname(absoluteOutputPath), { recursive: true });

  const app = initializeApp(
    { credential: applicationDefault(), projectId },
    `firebase-auth-export-${Date.now()}`,
  );

  try {
    const auth = getAuth(app);
    const users = [];
    let pageToken;

    do {
      const page = await auth.listUsers(1000, pageToken);
      users.push(...page.users.map((user) => ({
        uid: user.uid,
        email: user.email ?? null,
        emailVerified: user.emailVerified,
        disabled: user.disabled,
        displayName: user.displayName ?? null,
        phoneNumber: user.phoneNumber ?? null,
        photoURL: user.photoURL ?? null,
        customClaims: user.customClaims ?? {},
      })));
      pageToken = page.pageToken;
    } while (pageToken);

    await writeFile(absoluteOutputPath, JSON.stringify(users), { flag: 'wx' });
    console.log(
      `Exported ${users.length} Firebase Auth accounts to ${absoluteOutputPath}. `
      + 'No password hashes or passwords were exported.',
    );
  } finally {
    await app.delete();
  }
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
  main().catch((error) => {
    console.error('Firebase Auth export failed:', error);
    process.exitCode = 1;
  });
}
