import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { ConfigError } from './errors.js';

export interface Settings {
    baseUrl: string;
    token: string;
}

export interface SettingsSource {
    env: Record<string, string | undefined>;
    home: string;
}

const LOCAL_HOSTS = /^(localhost|127\.0\.0\.1|\[::1\])$|\.(localhost|test)$/;

export function credentialsPath(home: string): string {
    return join(home, '.config', 'tracker', 'credentials');
}

export function loadSettings({ env, home }: SettingsSource): Settings {
    const file = readCredentials(credentialsPath(home));
    const token = present(env.TRACKER_TOKEN) ?? file.token;
    const url = present(env.TRACKER_URL) ?? file.url;

    if (token === undefined) {
        throw new ConfigError(
            `No tracker token. Set TRACKER_TOKEN, or put the token in ${credentialsPath(home)}.`,
        );
    }

    if (url === undefined) {
        throw new ConfigError(
            `No tracker URL. Set TRACKER_URL, or add a "url=https://..." line to ${credentialsPath(home)}.`,
        );
    }

    return { token, baseUrl: normaliseBaseUrl(url) };
}

/**
 * The file is either a bare token on one line (the original format) or
 * `token=` / `url=` lines.
 */
function readCredentials(path: string): { token?: string; url?: string } {
    let contents: string;

    try {
        contents = readFileSync(path, 'utf8');
    } catch {
        return {};
    }

    const lines = contents
        .split(/\r?\n/)
        .map((line) => line.trim())
        .filter((line) => line !== '' && !line.startsWith('#'));
    const pairs = lines.map((line) => /^(token|url)\s*=\s*(.*)$/i.exec(line));

    if (pairs.every((pair) => pair === null)) {
        return { token: present(lines[0]) };
    }

    const values: Record<string, string> = {};

    for (const pair of pairs) {
        if (pair !== null) {
            values[pair[1]!.toLowerCase()] = pair[2]!;
        }
    }

    return { token: present(values.token), url: present(values.url) };
}

function present(value: string | undefined): string | undefined {
    const trimmed = value?.trim();

    return trimmed === undefined || trimmed === '' ? undefined : trimmed;
}

function normaliseBaseUrl(raw: string): string {
    let url: URL;

    try {
        url = new URL(raw);
    } catch {
        throw new ConfigError('TRACKER_URL is not a URL.');
    }

    const local = LOCAL_HOSTS.test(url.hostname);

    if (url.protocol !== 'https:' && !(url.protocol === 'http:' && local)) {
        throw new ConfigError(
            `TRACKER_URL must use https (plain http is only allowed for localhost and *.test): ${url.protocol}//${url.host}`,
        );
    }

    if (
        url.username !== '' ||
        url.password !== '' ||
        url.search !== '' ||
        url.hash !== ''
    ) {
        throw new ConfigError(
            'TRACKER_URL must be a plain address, without credentials, query or fragment.',
        );
    }

    const path = url.pathname.replace(/\/+$/, '').replace(/\/api$/, '');

    return `${url.origin}${path}`;
}
