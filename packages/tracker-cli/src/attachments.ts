import { readFile, stat } from 'node:fs/promises';
import { basename, resolve } from 'node:path';
import type { TrackerClient } from './client.js';
import { UsageError } from './errors.js';
import { MAX_ATTACHMENT_BYTES } from './inputs.js';

/**
 * Checked before anything is filed, so a typo never leaves a ticket without
 * its files.
 */
export async function checkAttachments(
    paths: readonly string[],
): Promise<string[]> {
    const resolved = paths.map((path) => resolve(path));
    const missing: string[] = [];
    const tooBig: string[] = [];

    for (const path of resolved) {
        const info = await stat(path).catch(() => null);

        if (info === null || !info.isFile()) {
            missing.push(path);
        } else if (info.size > MAX_ATTACHMENT_BYTES) {
            tooBig.push(path);
        }
    }

    if (missing.length > 0) {
        throw new UsageError(`--attach: no such file: ${missing.join(', ')}`);
    }

    if (tooBig.length > 0) {
        throw new UsageError(
            `--attach: over the 20 MB limit: ${tooBig.join(', ')}`,
        );
    }

    return resolved;
}

export async function uploadFiles(
    client: TrackerClient,
    issue: string,
    paths: readonly string[],
): Promise<string[]> {
    const names: string[] = [];

    for (const path of paths) {
        const data = new Blob([await readFile(path)]);
        const attachment = await client.uploadAttachment(
            issue,
            basename(path),
            data,
        );
        names.push(attachment.name);
    }

    return names;
}
