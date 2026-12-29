import { statusToneClasses } from '@/lib/status';

/** Badge colours: a critical advisory is an Error, the others a Warning (SPEC §11.10). */
export const advisoryToneClasses: Record<App.Enums.AdvisorySeverity, string> = {
    critical: statusToneClasses.error,
    high: statusToneClasses.warning,
    medium: statusToneClasses.warning,
    low: statusToneClasses.unknown,
};

export function hasCritical(
    advisories: { severity: App.Enums.AdvisorySeverity }[],
): boolean {
    return advisories.some((advisory) => advisory.severity === 'critical');
}
