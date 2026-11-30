import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { loadSettings } from '../src/config.js';
import { emptyHome } from './helpers.js';

function homeWithCredentials(contents: string): string {
    const home = emptyHome();
    mkdirSync(join(home, '.config', 'tracker'), { recursive: true });
    writeFileSync(join(home, '.config', 'tracker', 'credentials'), contents);

    return home;
}

describe('loadSettings', () => {
    it('prefers TRACKER_TOKEN and TRACKER_URL from the environment', () => {
        const home = homeWithCredentials(
            'token=file-token\nurl=https://file.example\n',
        );

        expect(
            loadSettings({
                env: {
                    TRACKER_TOKEN: 'env-token',
                    TRACKER_URL: 'https://env.example',
                },
                home,
            }),
        ).toEqual({ token: 'env-token', baseUrl: 'https://env.example' });
    });

    it('reads a bare one-line token file, the format the old script used', () => {
        const home = homeWithCredentials('12|abcdef\n');

        expect(
            loadSettings({
                env: { TRACKER_URL: 'https://tracker.example' },
                home,
            }),
        ).toEqual({ token: '12|abcdef', baseUrl: 'https://tracker.example' });
    });

    it('reads token and url lines from the credentials file', () => {
        const home = homeWithCredentials(
            '# tracker\ntoken = 12|abcdef\nurl = https://tracker.example/\n',
        );

        expect(loadSettings({ env: {}, home })).toEqual({
            token: '12|abcdef',
            baseUrl: 'https://tracker.example',
        });
    });

    it('has no default URL', () => {
        const home = homeWithCredentials('12|abcdef');

        expect(() => loadSettings({ env: {}, home })).toThrow(/TRACKER_URL/);
    });

    it('fails clearly when there is no token at all', () => {
        expect(() =>
            loadSettings({
                env: { TRACKER_URL: 'https://tracker.example' },
                home: emptyHome(),
            }),
        ).toThrow(/TRACKER_TOKEN/);
    });

    it('treats a whitespace-only token as missing', () => {
        expect(() =>
            loadSettings({
                env: {
                    TRACKER_URL: 'https://tracker.example',
                    TRACKER_TOKEN: '   ',
                },
                home: emptyHome(),
            }),
        ).toThrow(/TRACKER_TOKEN/);
    });

    it('strips a trailing /api so the client does not double it', () => {
        expect(
            loadSettings({
                env: {
                    TRACKER_URL: 'https://tracker.example/api/',
                    TRACKER_TOKEN: 't',
                },
                home: emptyHome(),
            }).baseUrl,
        ).toBe('https://tracker.example');
    });

    it.each([
        'http://tracker.example',
        'ftp://tracker.example',
        'https://user:secret@tracker.example',
        'https://tracker.example/?next=evil',
        'not a url',
    ])('refuses to send a token to %s', (url) => {
        expect(() =>
            loadSettings({
                env: { TRACKER_URL: url, TRACKER_TOKEN: 't' },
                home: emptyHome(),
            }),
        ).toThrow(/TRACKER_URL/);
    });

    it('never echoes credentials from a bad TRACKER_URL', () => {
        expect(() =>
            loadSettings({
                env: {
                    TRACKER_URL: 'http://user:hunter2@tracker.example',
                    TRACKER_TOKEN: 't',
                },
                home: emptyHome(),
            }),
        ).toThrow(/^(?!.*hunter2)/s);
    });

    it.each([
        'http://localhost:8000',
        'http://127.0.0.1:8000',
        'http://tracker.test',
        'http://tracker.localhost',
    ])('allows plain http for the local dev host %s', (url) => {
        expect(
            loadSettings({
                env: { TRACKER_URL: url, TRACKER_TOKEN: 't' },
                home: emptyHome(),
            }).baseUrl,
        ).toBe(url);
    });
});
