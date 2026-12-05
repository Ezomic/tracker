import { homedir } from 'node:os';
import { describe, expect, it } from 'vitest';
import { TrackerClient } from '../../src/client.js';
import { loadSettings } from '../../src/config.js';

// Runs against a real tracker, and creates (then archives) an issue there, so
// it only runs when both values are in the environment: `npm run test:smoke`.
const baseUrl = process.env.TRACKER_URL;
const token = process.env.TRACKER_TOKEN;

describe.skipIf(!baseUrl || !token)(
    'smoke test against a running tracker',
    () => {
        it('creates an issue with every required field and reads it back', async () => {
            const tracker = new TrackerClient(
                loadSettings({ env: process.env, home: homedir() }),
            );

            const [project] = await tracker.listProjects();
            expect(
                project,
                'the token needs at least one project',
            ).toBeDefined();

            const [template] = await tracker.listTemplates(project!.key);
            expect(
                template,
                `project ${project!.key} needs at least one template`,
            ).toBeDefined();

            const title = `CLI smoke test ${new Date().toISOString()}`;
            const created = await tracker.createIssue({
                project: project!.key,
                title,
                template: template!.name,
            });

            try {
                const issue = await tracker.getIssue(created.identifier);

                expect(issue.identifier).toBe(created.identifier);
                expect(issue.title).toBe(title);
                expect(issue.project).toBe(project!.key);
            } finally {
                await tracker.archiveIssue(
                    created.identifier,
                    'CLI smoke test',
                );
            }
        });
    },
);
