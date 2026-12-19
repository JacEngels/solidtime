import { usePage } from '@inertiajs/vue3';

const page = usePage<{
    auth: {
        permissions: string[];
    };
}>();

function currentUserHasPermission(permission: string) {
    if (Array.isArray(page.props.auth.permissions)) {
        return page.props.auth.permissions.includes(permission);
    }
    return false;
}

export function canUpdateOrganization() {
    return currentUserHasPermission('organizations:update');
}

export function canViewProjects() {
    return currentUserHasPermission('projects:view');
}

export function canCreateProjects() {
    return currentUserHasPermission('projects:create');
}

export function canUpdateProjects() {
    return currentUserHasPermission('projects:update');
}

export function canDeleteProjects() {
    return currentUserHasPermission('projects:delete');
}

export function canViewProjectMembers() {
    return currentUserHasPermission('project-members:view');
}

export function canCreateTasks() {
    return currentUserHasPermission('tasks:create');
}

export function canUpdateTasks() {
    return currentUserHasPermission('tasks:update');
}

export function canDeleteTasks() {
    return currentUserHasPermission('tasks:delete');
}

export function canCreateClients() {
    return currentUserHasPermission('clients:create');
}

export function canUpdateClients() {
    return currentUserHasPermission('clients:update');
}

export function canDeleteClients() {
    return currentUserHasPermission('clients:delete');
}

export function canViewClients() {
    return currentUserHasPermission('clients:view');
}

export function canViewMembers() {
    return currentUserHasPermission('members:view');
}

export function canUpdateMembers() {
    return currentUserHasPermission('members:update');
}

export function canDeleteMembers() {
    return currentUserHasPermission('members:delete');
}

export function canMergeMembers() {
    return currentUserHasPermission('members:merge-into');
}

export function canMakeMembersPlaceholders() {
    return currentUserHasPermission('members:make-placeholder');
}

export function canInvitePlaceholderMembers() {
    return currentUserHasPermission('members:invite-placeholder');
}

export function canCreateInvitations() {
    return currentUserHasPermission('invitations:create');
}

export function canViewTags() {
    return currentUserHasPermission('tags:view');
}

export function canCreateTags() {
    return currentUserHasPermission('tags:create');
}

export function canUpdateTags() {
    return currentUserHasPermission('tags:update');
}

export function canDeleteTags() {
    return currentUserHasPermission('tags:delete');
}

export function canManageBilling() {
    return currentUserHasPermission('billing');
}

// Reports are either visible for the organization or private (only for the member that created them). Employees can
// only manage their own private reports (`reports:*:own`).
export function canViewReport() {
    return currentUserHasPermission('reports:view') || currentUserHasPermission('reports:view:own');
}
export function canUpdateReport(report?: { visibility: 'private' | 'organization' }) {
    if (report?.visibility === 'private') {
        return (
            currentUserHasPermission('reports:update') ||
            currentUserHasPermission('reports:update:own')
        );
    }
    return currentUserHasPermission('reports:update');
}
export function canDeleteReport(report?: { visibility: 'private' | 'organization' }) {
    if (report?.visibility === 'private') {
        return (
            currentUserHasPermission('reports:delete') ||
            currentUserHasPermission('reports:delete:own')
        );
    }
    return currentUserHasPermission('reports:delete');
}
// Whether the user can create reports that are visible for the organization or public (not only private ones)
export function canCreateOrganizationReports() {
    return currentUserHasPermission('reports:create');
}

export function canViewAllTimeEntries() {
    return currentUserHasPermission('time-entries:view:all');
}
export function canViewInvoices() {
    return currentUserHasPermission('invoices:view');
}
export function canUpdateInvoiceSettings() {
    return currentUserHasPermission('invoice-settings:update');
}
export function canCreateReports() {
    return (
        currentUserHasPermission('reports:create') || currentUserHasPermission('reports:create:own')
    );
}

// Goal permissions are split by the type of goal they reach: `:own` covers the goals a member sets for
// themselves, `:organization-type` the organization goals of the team goals extension. The helpers without a
// suffix answer whether the member reaches at least one of the two, which is what the UI entry points need.
export function canViewOwnGoals() {
    return currentUserHasPermission('goals:view:own');
}
export function canViewOrganizationGoals() {
    return currentUserHasPermission('goals:view:organization-type');
}
export function canViewGoals() {
    return canViewOwnGoals() || canViewOrganizationGoals();
}
export function canCreateOwnGoals() {
    return currentUserHasPermission('goals:create:own');
}
export function canCreateOrganizationGoals() {
    return currentUserHasPermission('goals:create:organization-type');
}
export function canCreateGoals() {
    return canCreateOwnGoals() || canCreateOrganizationGoals();
}
export function canUpdateOwnGoals() {
    return currentUserHasPermission('goals:update:own');
}
export function canUpdateOrganizationGoals() {
    return currentUserHasPermission('goals:update:organization-type');
}
export function canUpdateGoals() {
    return canUpdateOwnGoals() || canUpdateOrganizationGoals();
}
export function canDeleteOwnGoals() {
    return currentUserHasPermission('goals:delete:own');
}
export function canDeleteOrganizationGoals() {
    return currentUserHasPermission('goals:delete:organization-type');
}
export function canDeleteGoals() {
    return canDeleteOwnGoals() || canDeleteOrganizationGoals();
}

export function canViewCustomFields() {
    return currentUserHasPermission('custom-fields:view');
}

export function canManageCustomFields() {
    return (
        currentUserHasPermission('custom-fields:create') &&
        currentUserHasPermission('custom-fields:update') &&
        currentUserHasPermission('custom-fields:delete')
    );
}
