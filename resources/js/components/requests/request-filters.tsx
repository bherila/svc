import { Link, router } from '@inertiajs/react';
import { OptionSelect } from '@/components/ui/option-select';
import type {
    RequestInboxFilterField,
    RequestInboxFilters,
} from '@/types/requests';

/**
 * Where choosing `value` in a filter goes: the finished URL the server sent
 * with that option, or null when it is the current choice or not an option.
 */
export function filterUrl(
    field: RequestInboxFilterField,
    value: string,
): string | null {
    if (value === field.value) {
        return null;
    }

    return field.options.find((option) => option.value === value)?.url ?? null;
}

/**
 * The inbox's filters beside its tabs: client (across clients only), type,
 * assignee and priority. Each choice is a visit to a URL the server sent, so a
 * filter survives a reload and a shared link, and the tabs keep it.
 */
export function RequestFilters({ filters }: { filters: RequestInboxFilters }) {
    if (filters.fields.length === 0) {
        return null;
    }

    return (
        <div
            role="group"
            aria-label="Filter requests by"
            className="flex min-w-0 flex-wrap items-center gap-2"
        >
            {filters.fields.map((field) => (
                <OptionSelect
                    key={field.key}
                    aria-label={field.label}
                    value={field.value}
                    options={field.options.map(({ value, label }) => ({
                        value,
                        label,
                    }))}
                    onValueChange={(value) => {
                        const url = filterUrl(field, value);

                        if (url !== null) {
                            router.visit(url, { preserveScroll: true });
                        }
                    }}
                    className="w-auto max-w-full min-w-36 overflow-hidden sm:max-w-64"
                />
            ))}
            {filters.clear_url !== null && (
                <Link
                    href={filters.clear_url}
                    className="inline-flex min-h-8 items-center px-1 text-sm underline underline-offset-4 pointer-coarse:min-h-11"
                >
                    Clear filters
                </Link>
            )}
        </div>
    );
}
