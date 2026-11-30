import { formatCount } from '@/lib/formatCount';

const financeNames = ['финансовый отдел', 'отдел финансов', 'финансы'];
const namesByRole = new Map([
    ['accountant', [...financeNames, 'бухгалтерия', 'отдел бухгалтерии']],
    ['treasurer', [...financeNames, 'казначейство', 'отдел казначейства']],
    ['supplier', ['отдел снабжения', 'снабжение', 'отдел закупок', 'закупки']],
]);

export function recommendDepartments<
    T extends { name: string; project_id: number | null },
>(departments: readonly T[], projectIds: readonly number[], role: string) {
    const names = namesByRole.get(role) ?? [];

    return departments
        .map((department) => ({
            ...department,
            recommended:
                department.project_id !== null &&
                projectIds.includes(department.project_id) &&
                names.includes(
                    department.name.trim().toLowerCase().replace(/\s+/g, ' '),
                ),
        }))
        .sort((a, b) => Number(b.recommended) - Number(a.recommended));
}

export function departmentRecommendationStatus(
    departments: readonly { recommended: boolean }[],
) {
    const count = departments.filter(
        (department) => department.recommended,
    ).length;

    return count
        ? formatCount(count, [
              'рекомендованный отдел',
              'рекомендованных отдела',
              'рекомендованных отделов',
          ])
        : '';
}
