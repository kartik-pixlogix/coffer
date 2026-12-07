import { router, usePage } from '@inertiajs/react';
import { createContext, useContext, useState } from 'react';
import type { ReactNode } from 'react';
import { switchMethod } from '@/routes/companies';
import type { Can, CompanySummary, WorkspaceSummary } from '@/types';

type ShellContextValue = {
    workspace: WorkspaceSummary;
    companies: CompanySummary[];
    currentCompany: CompanySummary;
    can: Can;
    switchCompany: (id: number) => void;
    /** The company being switched to, while the switch loads. */
    switchingTo: CompanySummary | null;
};

const ShellContext = createContext<ShellContextValue | null>(null);

/**
 * Workspace, companies and permissions for the shell (switcher, breadcrumb, rail),
 * from the shared Inertia props. Switching asks the server, which keeps the
 * choice in the session and lands on the role's first page (spec §2). While it
 * loads, a "Switching to …" overlay says what is happening and blocks double clicks.
 */
export function ShellProvider({ children }: { children: ReactNode }) {
    const { workspace, companies, currentCompany, can } = usePage().props;
    const [switchingTo, setSwitchingTo] = useState<CompanySummary | null>(null);

    if (workspace === null || currentCompany === null) {
        throw new Error('The app shell needs a current company.');
    }

    return (
        <ShellContext.Provider
            value={{
                workspace,
                companies,
                currentCompany,
                can,
                switchingTo,
                switchCompany: (id) => {
                    if (id === currentCompany.id || switchingTo !== null) {
                        return;
                    }

                    setSwitchingTo(companies.find((c) => c.id === id) ?? null);
                    router.post(
                        switchMethod(id).url,
                        {},
                        { onFinish: () => setSwitchingTo(null) },
                    );
                },
            }}
        >
            {children}
            {switchingTo && (
                <div className="sw-overlay" role="status" aria-live="polite">
                    <div className="sw-card cf-card">
                        <span className="cf-spinner" aria-hidden="true" />
                        <span className="t-body">
                            Switching to <strong>{switchingTo.name}</strong>…
                        </span>
                    </div>
                </div>
            )}
        </ShellContext.Provider>
    );
}

export function useShell(): ShellContextValue {
    const value = useContext(ShellContext);

    if (value === null) {
        throw new Error('useShell must be used inside <ShellProvider>.');
    }

    return value;
}
