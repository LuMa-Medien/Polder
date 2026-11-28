// Dünne Hülle um die Endpunkte „Dateien“, „Freigaben“ und „Workspaces“ (docs/API.md). Fehler sind ApiError.

import { api } from './api.js';

const q = (params) => {
  const u = new URLSearchParams();
  for (const [k, v] of Object.entries(params)) if (v !== undefined && v !== null && v !== '') u.set(k, String(v));
  const s = u.toString();
  return s ? `?${s}` : '';
};

/** GET /files/folders/{id|root}/children → { folder, path, items, nextCursor } */
export const listChildren = (folderId, { cursor, limit = 200, sort = 'name', order = 'asc', signal } = {}) =>
  api(`/files/folders/${folderId || 'root'}/children${q({ cursor, limit, sort, order })}`, { signal });

export const getNode = (id) => api(`/files/nodes/${id}`);

export const createFolder = (parentId, name, onConflict = 'fail') =>
  api('/files/folders', { method: 'POST', json: { parentId, name, onConflict } });

export const renameNode = (id, name, onConflict = 'fail') => api(`/files/nodes/${id}`, { method: 'PATCH', json: { name, onConflict } });

export const moveNode = (id, parentId, onConflict = 'fail') => api(`/files/nodes/${id}`, { method: 'PATCH', json: { parentId, onConflict } });

export const trashNode = (id) => api(`/files/nodes/${id}`, { method: 'DELETE' });

export const restoreNode = (id, onConflict = 'rename') => api(`/files/nodes/${id}/restore`, { method: 'POST', json: { onConflict } });

export const listTrash = ({ cursor, limit = 200 } = {}) => api(`/files/trash${q({ cursor, limit })}`);

export const purgeNode = (id) => api(`/files/trash/${id}`, { method: 'DELETE' });

export const emptyTrash = () => api('/files/trash/empty', { method: 'POST' });

export const searchFiles = (text, limit = 50, signal) => api(`/files/search${q({ q: text, limit })}`, { signal });

export const filesUsage = () => api('/files/usage');

export const listVersions = (id) => api(`/files/nodes/${id}/versions`);

export const restoreVersion = (id, versionId) => api(`/files/nodes/${id}/versions/${versionId}/restore`, { method: 'POST' });

export const listShared = () => api('/files/shared');

// Freigaben
export const listMembers = (id) => api(`/files/nodes/${id}/shares`);

export const inviteMember = (id, email, role, message) =>
  api(`/files/nodes/${id}/shares`, { method: 'POST', json: { email, role, ...(message ? { message } : {}) } });

export const changeRole = (memberId, role) => api(`/files/shares/${memberId}`, { method: 'PATCH', json: { role } });

export const removeMember = (memberId) => api(`/files/shares/${memberId}`, { method: 'DELETE' });

export const listInvitations = () => api('/invitations');

export const acceptInvitation = (id) => api(`/invitations/${id}/accept`, { method: 'POST' });

export const declineInvitation = (id) => api(`/invitations/${id}/decline`, { method: 'POST' });

export const acceptToken = (token) => api('/invitations/accept-token', { method: 'POST', json: { token } });

// Workspaces (öffentliche Links zu einem eigenen Ordner)
export const listWorkspaces = () => api('/workspaces');

export const getWorkspace = (id) => api(`/workspaces/${id}`);

export const createWorkspace = (name, folderId = null) => api('/workspaces', { method: 'POST', json: { name, folderId }, retries: 0 });

export const updateWorkspace = (id, changes) => api(`/workspaces/${id}`, { method: 'PATCH', json: changes, retries: 0 });

export const deleteWorkspace = (id) => api(`/workspaces/${id}`, { method: 'DELETE', retries: 0 });

export const createWorkspaceLink = (id, link) => api(`/workspaces/${id}/links`, { method: 'POST', json: link, retries: 0 });

export const updateWorkspaceLink = (linkId, changes) => api(`/workspace-links/${linkId}`, { method: 'PATCH', json: changes, retries: 0 });

export const revokeWorkspaceLink = (linkId) => api(`/workspace-links/${linkId}`, { method: 'DELETE', retries: 0 });

export const workspaceActivity = (id, limit = 100) => api(`/workspaces/${id}/activity${q({ limit })}`);

/** Nachweis einer über einen Workspace-Link hochgeladenen Datei inkl. Volltext des Nutzungsrechts. */
export const getWorkspaceUpload = (id) => api(`/files/nodes/${id}/workspace-upload`);
