import AdminLayout from "@/components/administrators/admin-layout";
import { DeskShell } from "@/components/dashboards/desk-shell";
import type { DeskProps } from "@/components/dashboards/types";
import { Head } from "@inertiajs/react";

/**
 * Administrative Desk Page Wrapper.
 *
 * Wraps role-scoped administrative desks in the unified AdminLayout, with
 * metadata and the shared administrator layout.
 */
export default function AdministratorDesk({ desk, desks, context, scope, generated_at, kpis, queues, trends, tables }: DeskProps) {
    const deskTitle = desk.title.endsWith("Desk") ? desk.title : `${desk.title} Desk`;
    const pageTitle = `${deskTitle} | Dashboard`;

    return (
        <AdminLayout title={deskTitle}>
            <Head>
                <title>{pageTitle}</title>
                <meta name="description" content={desk.description} />
                <meta name="robots" content="noindex,nofollow" />
            </Head>

            <div className="py-2">
                <DeskShell
                    key={desk.id}
                    desk={desk}
                    desks={desks}
                    context={context}
                    scope={scope}
                    generated_at={generated_at}
                    kpis={kpis}
                    queues={queues}
                    trends={trends}
                    tables={tables}
                />
            </div>
        </AdminLayout>
    );
}
