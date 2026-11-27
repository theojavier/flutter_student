import { mkdir, readdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { applicationDefault, initializeApp } from 'firebase-admin/app';
import {
  DocumentReference,
  FieldPath,
  GeoPoint,
  getFirestore,
  Timestamp,
} from 'firebase-admin/firestore';

const DEFAULT_PAGE_SIZE = 200;
const DEFAULT_MAX_DOCUMENTS_PER_CHUNK = 500;
const DEFAULT_MAX_BYTES_PER_CHUNK = 8 * 1024 * 1024;

export function toJsonCompatible(value) {
  if (value instanceof Timestamp) {
    return { seconds: value.seconds, nanoseconds: value.nanoseconds };
  }
  if (value instanceof DocumentReference) {
    return { __firestoreType: 'reference', path: value.path };
  }
  if (value instanceof GeoPoint) {
    return {
      __firestoreType: 'geoPoint',
      latitude: value.latitude,
      longitude: value.longitude,
    };
  }
  if (Buffer.isBuffer(value)) {
    return { __firestoreType: 'bytes', base64: value.toString('base64') };
  }
  if (Array.isArray(value)) {
    return value.map(toJsonCompatible);
  }
  if (value !== null && typeof value === 'object') {
    return Object.fromEntries(
      Object.entries(value).map(([key, child]) => [key, toJsonCompatible(child)]),
    );
  }

  return value;
}

class ChunkWriter {
  constructor(outputDirectory, maxDocuments, maxBytes) {
    this.outputDirectory = outputDirectory;
    this.maxDocuments = maxDocuments;
    this.maxBytes = maxBytes;
    this.chunkNumber = 0;
    this.documentCount = 0;
    this.totalDocuments = 0;
    this.chunkBytes = 0;
    this.records = Object.create(null);
  }

  async add(documentPath, data) {
    const compatibleData = toJsonCompatible(data);
    const serializedEntry = `${JSON.stringify(documentPath)}:${JSON.stringify(compatibleData)}`;
    const entryBytes = Buffer.byteLength(serializedEntry, 'utf8') + 1;

    if (
      this.documentCount > 0
      && (this.documentCount >= this.maxDocuments || this.chunkBytes + entryBytes > this.maxBytes)
    ) {
      await this.flush();
    }

    this.records[documentPath] = compatibleData;
    this.documentCount += 1;
    this.totalDocuments += 1;
    this.chunkBytes += entryBytes;

    if (this.documentCount >= this.maxDocuments || this.chunkBytes >= this.maxBytes) {
      await this.flush();
    }
  }

  async flush() {
    if (this.documentCount === 0) {
      return;
    }

    this.chunkNumber += 1;
    const name = `firestore-${String(this.chunkNumber).padStart(6, '0')}.json`;
    const outputPath = path.join(this.outputDirectory, name);
    await writeFile(outputPath, JSON.stringify(this.records), { flag: 'wx' });
    this.records = Object.create(null);
    this.documentCount = 0;
    this.chunkBytes = 0;
  }
}

function readOption(name, fallback) {
  const index = process.argv.indexOf(name);
  if (index === -1) {
    return fallback;
  }

  const value = process.argv[index + 1];
  if (!value || value.startsWith('--')) {
    throw new Error(`Missing value for ${name}.`);
  }

  return value;
}

function positiveInteger(value, name) {
  const parsed = Number(value);
  if (!Number.isSafeInteger(parsed) || parsed < 1) {
    throw new Error(`${name} must be a positive integer.`);
  }

  return parsed;
}

async function exportCollection(collection, writer) {
  let lastDocument;

  while (true) {
    let query = collection.orderBy(FieldPath.documentId()).limit(DEFAULT_PAGE_SIZE);
    if (lastDocument) {
      query = query.startAfter(lastDocument);
    }

    const page = await query.get();
    if (page.empty) {
      return;
    }

    for (const document of page.docs) {
      await writer.add(document.ref.path, document.data());

      const subcollections = await document.ref.listCollections();
      for (const subcollection of subcollections) {
        await exportCollection(subcollection, writer);
      }
    }

    lastDocument = page.docs[page.docs.length - 1];
    if (page.size < DEFAULT_PAGE_SIZE) {
      return;
    }
  }
}

async function main() {
  if (process.argv.includes('--help')) {
    console.log(
      'Usage: node export-firestore.mjs --project PROJECT_ID --output EMPTY_DIRECTORY '
      + '[--database (default)] [--max-documents-per-chunk 500] [--max-bytes-per-chunk 8388608]',
    );
    return;
  }

  const projectId = readOption('--project');
  const outputDirectory = path.resolve(readOption('--output'));
  const databaseId = readOption('--database', '(default)');
  const maxDocuments = positiveInteger(
    readOption('--max-documents-per-chunk', String(DEFAULT_MAX_DOCUMENTS_PER_CHUNK)),
    '--max-documents-per-chunk',
  );
  const maxBytes = positiveInteger(
    readOption('--max-bytes-per-chunk', String(DEFAULT_MAX_BYTES_PER_CHUNK)),
    '--max-bytes-per-chunk',
  );

  if (!projectId) {
    throw new Error('Provide --project with your Firebase/Google Cloud project ID.');
  }

  await mkdir(outputDirectory, { recursive: true });
  if ((await readdir(outputDirectory)).length > 0) {
    throw new Error(`Output directory must be empty: ${outputDirectory}`);
  }

  const app = initializeApp(
    { credential: applicationDefault(), projectId },
    `firestore-export-${Date.now()}`,
  );

  try {
    const firestore = getFirestore(app, databaseId);
    const writer = new ChunkWriter(outputDirectory, maxDocuments, maxBytes);
    const collections = await firestore.listCollections();

    for (const collection of collections) {
      await exportCollection(collection, writer);
    }
    await writer.flush();

    console.log(
      `Exported ${writer.totalDocuments} documents in ${writer.chunkNumber} chunks to ${outputDirectory}. `
      + 'Review the chunk files before importing them into MySQL.',
    );
  } finally {
    await app.delete();
  }
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
  main().catch((error) => {
    console.error('Firestore export failed:', error);
    process.exitCode = 1;
  });
}
