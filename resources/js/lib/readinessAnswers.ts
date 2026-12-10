import { xsrfToken } from '@/lib/issueDraft';

export interface ReadinessAnswer {
    question: string;
    answer: string;
}

/**
 * The description with the answers added as bullets under a decisions heading:
 * under the existing one when the description already ends with that section,
 * so answering twice does not stack headings. An answer whose exact bullet is
 * already in the description is left out, so nothing is written twice.
 */
export function withDecisions(
    description: string,
    heading: string,
    answers: ReadinessAnswer[],
): string {
    const text = description.trimEnd();
    const lines = new Set(text.split('\n').map((line) => line.trim()));
    const fresh = [
        ...new Set(
            answers.map(
                ({ question, answer }) => `- **${question}** ${answer}`,
            ),
        ),
    ].filter((bullet) => !lines.has(bullet));

    if (fresh.length === 0) {
        return description;
    }

    const bullets = fresh.join('\n');
    const headings = [...text.matchAll(/^## (.+)$/gm)];
    const last = headings.at(-1)?.[1]?.trim();

    if (last === heading) {
        return `${text}\n${bullets}`;
    }

    return text === ''
        ? `## ${heading}\n\n${bullets}`
        : `${text}\n\n## ${heading}\n\n${bullets}`;
}

/**
 * Ask Claude to work the accepted answers into the ticket's text. Nothing is
 * saved; the caller keeps the current text as a version and saves this one.
 * Null when Claude or the network failed: the caller then lists the answers
 * under the decisions heading itself.
 */
export async function requestFoldedAnswers(
    url: string,
    answers: ReadinessAnswer[],
    cookie: string = document.cookie,
): Promise<string | null> {
    try {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(cookie),
            },
            body: JSON.stringify({ answers }),
        });
        const body = await response.json().catch(() => null);

        return response.ok && typeof body?.description === 'string'
            ? body.description
            : null;
    } catch {
        return null;
    }
}
