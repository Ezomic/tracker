import DOMPurify from 'dompurify';
import { marked } from 'marked';

// Scripts and handlers are DOMPurify's default; styles and form controls are
// allowed by default but let a note restyle the whole page or fake a login form.
const FORBIDDEN_TAGS = [
    'style',
    'form',
    'input',
    'button',
    'textarea',
    'select',
];

/**
 * @param imageUrl rewrites an image's address before it is rendered, e.g. to
 * load an image the browser cannot fetch itself through the tracker.
 */
export function renderMarkdown(
    source: string,
    imageUrl?: (src: string) => string,
): string {
    const html = marked.parse(source, {
        async: false,
        walkTokens: imageUrl
            ? (token) => {
                  if (token.type === 'image') {
                      token.href = imageUrl(token.href);
                  }
              }
            : undefined,
    });

    return DOMPurify.sanitize(html, {
        FORBID_TAGS: FORBIDDEN_TAGS,
        FORBID_ATTR: ['style', 'class', 'id', 'name'],
    });
}
