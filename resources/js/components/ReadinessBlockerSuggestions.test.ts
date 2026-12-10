import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n, setLocale } from '@/i18n';
import ReadinessBlockerSuggestions from './ReadinessBlockerSuggestions.vue';

const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    router: { post },
}));

const suggestions = [
    { identifier: 'PB-41', title: 'Company accounts' },
    { identifier: 'PB-42', title: 'Memberships' },
];

function mountSuggestions(props: Record<string, unknown> = {}) {
    return mount(ReadinessBlockerSuggestions, {
        props: { identifier: 'PB-43', suggestions, canLink: true, ...props },
        global: { plugins: [i18n] },
    });
}

describe('ReadinessBlockerSuggestions', () => {
    beforeEach(() => {
        setLocale('en');
        post.mockReset();
    });

    it('renders nothing without suggestions', () => {
        expect(mountSuggestions({ suggestions: [] }).html()).toBe(
            '<!--v-if-->',
        );
    });

    it('lists each ticket the check says this one depends on', () => {
        const text = mountSuggestions().text();

        expect(text).toContain('PB-41');
        expect(text).toContain('Company accounts');
        expect(text).toContain('PB-42');
        expect(text).toContain('Memberships');
    });

    it('links a suggestion as blocked by with one click', async () => {
        const wrapper = mountSuggestions();

        await wrapper.findAll('button')[1].trigger('click');

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/issues/PB-43/links');
        expect(post.mock.calls[0][1]).toEqual({
            relation: 'blocked_by',
            issue: 'PB-42',
        });
        expect(post.mock.calls[0][2]).toMatchObject({ preserveScroll: true });
    });

    it('links nothing until the button is clicked', () => {
        mountSuggestions();

        expect(post).not.toHaveBeenCalled();
    });

    it('shows no buttons to someone who cannot link', () => {
        const wrapper = mountSuggestions({ canLink: false });

        expect(wrapper.findAll('button')).toHaveLength(0);
        expect(wrapper.text()).toContain('PB-41');
    });
});
