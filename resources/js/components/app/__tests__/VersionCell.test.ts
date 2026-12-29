import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vite-plus/test';
import VersionCell from '@/components/app/VersionCell.vue';

describe('VersionCell', () => {
    it('shows the version in the mono font', () => {
        const wrapper = mount(VersionCell, { props: { version: '1.26.2' } });

        expect(wrapper.text()).toBe('1.26.2');
        expect(wrapper.classes()).toContain('font-mono');
        expect(wrapper.classes()).not.toContain('font-semibold');
        expect(wrapper.attributes('title')).toBeUndefined();
    });

    it('is orange and bold below the minimum, with the package version on hover', () => {
        const wrapper = mount(VersionCell, {
            props: {
                version: '3.0.13',
                packageVersion: '3.0.13-0ubuntu3.4',
                belowMinimum: true,
            },
        });

        expect(wrapper.classes()).toEqual(
            expect.arrayContaining(['font-semibold', 'text-orange-700']),
        );
        expect(wrapper.attributes('title')).toBe(
            'Package 3.0.13-0ubuntu3.4 · Below the minimum version',
        );
        expect(wrapper.find('.sr-only').text()).toBe('(below minimum)');
    });

    it('is orange when an advisory affects it and red when a critical one does', () => {
        const advisory = (
            severity: App.Enums.AdvisorySeverity,
        ): App.Data.Advisories.AdvisoryHitData => ({
            id: 1,
            label: 'CVE-2026-81887',
            title: 'Cross-site scripting',
            url: null,
            severity,
            fixed: '4.3.4',
        });
        const cell = (severity: App.Enums.AdvisorySeverity) =>
            mount(VersionCell, {
                props: { version: 'v4.3.3', advisories: [advisory(severity)] },
            });

        expect(cell('high').classes()).toContain('text-orange-700');
        expect(cell('critical').classes()).toContain('text-status-error-fg');
        expect(cell('critical').attributes('title')).toBe(
            'Affected by CVE-2026-81887',
        );
        expect(cell('critical').find('.sr-only').text()).toBe(
            '(affected by an advisory)',
        );
    });

    it('shows a placeholder when there is no version', () => {
        expect(mount(VersionCell, { props: { version: null } }).text()).toBe(
            '—',
        );
        expect(
            mount(VersionCell, {
                props: { version: null, placeholder: 'not configured' },
            }).text(),
        ).toBe('not configured');
    });
});
