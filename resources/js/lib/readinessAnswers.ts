export interface ReadinessAnswer {
    question: string;
    answer: string;
}

/**
 * The description with the answers added as bullets under a decisions heading:
 * under the existing one when the description already ends with that section,
 * so answering twice does not stack headings.
 */
export function withDecisions(
    description: string,
    heading: string,
    answers: ReadinessAnswer[],
): string {
    const bullets = answers
        .map(({ question, answer }) => `- **${question}** ${answer}`)
        .join('\n');
    const text = description.trimEnd();
    const headings = [...text.matchAll(/^## (.+)$/gm)];
    const last = headings.at(-1)?.[1]?.trim();

    if (last === heading) {
        return `${text}\n${bullets}`;
    }

    return text === ''
        ? `## ${heading}\n\n${bullets}`
        : `${text}\n\n## ${heading}\n\n${bullets}`;
}
