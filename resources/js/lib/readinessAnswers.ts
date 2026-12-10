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
