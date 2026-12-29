import { apiRequest } from './api';
import { User } from '../types';

// Shared user-account editing (FE-09): UsersManagement and SettingsView
// both edit the same accounts through PUT /api/users/{id}. The load,
// validation and save live here once so the two screens cannot drift
// (different password rules, payload fields or branch filtering).

export interface ManagedUser extends User {
  role_id?: number;
}

export interface BranchOption {
  id: number;
  name: string;
  status?: string;
}

export interface UserEditFields {
  name: string;
  email: string;
  role_id: number;
  branch_id: number;
  status: string;
  /** Empty = keep the current password. */
  password: string;
  confirmPassword: string;
}

/** Role id for a user row (backend sends role_id; role name is fallback). */
export const roleIdForUser = (u: ManagedUser): number =>
  Number(u.role_id) || (u.role === 'ADMIN' ? 1 : 2);

/**
 * Branches a user may be assigned to: ACTIVE ones, plus the user's
 * current branch even if it was later deactivated (so saving an
 * unrelated field does not silently move them).
 */
export const assignableBranches = (
  branches: BranchOption[],
  currentBranchId?: number
): BranchOption[] =>
  branches.filter(
    (b) => !b.status || b.status === 'ACTIVE' || Number(b.id) === Number(currentBranchId)
  );

/** English validation error for the edit form, or null when valid. */
export const validateUserEdit = (fields: UserEditFields): string | null => {
  if (!fields.name.trim()) return 'Full name is required.';
  if (fields.password) {
    if (fields.password.length < 10) return 'Password must be at least 10 characters long.';
    if (fields.password !== fields.confirmPassword) {
      return 'Passwords do not match. Please re-enter.';
    }
  }
  return null;
};

/**
 * PUT /api/users/{id}. Username is not editable on the backend, so it is
 * shown read-only by both screens and never sent. A non-empty password
 * resets the password (and revokes that user's sessions server-side).
 */
export const updateUserCredentials = (userId: number, fields: UserEditFields) =>
  apiRequest(`/api/users/${userId}`, {
    method: 'PUT',
    body: JSON.stringify({
      name: fields.name.trim(),
      email: fields.email.trim(),
      role_id: fields.role_id,
      branch_id: fields.branch_id,
      status: fields.status,
      password: fields.password || undefined,
    }),
  });

export interface ManagedUsersLoad {
  users: ManagedUser[] | null;
  branches: BranchOption[] | null;
  usersError: string | null;
  branchesError: string | null;
}

/** Load users + branches together; each failure is reported separately. */
export const fetchManagedUsers = async (): Promise<ManagedUsersLoad> => {
  const [res, branchRes] = await Promise.all([
    apiRequest<ManagedUser[]>('/api/users'),
    apiRequest<BranchOption[]>('/api/branches'),
  ]);
  return {
    users: res.success && Array.isArray(res.data) ? res.data : null,
    branches: branchRes.success && Array.isArray(branchRes.data) ? branchRes.data : null,
    usersError:
      res.success && Array.isArray(res.data)
        ? null
        : res.message || 'Failed to load user accounts.',
    branchesError:
      branchRes.success && Array.isArray(branchRes.data)
        ? null
        : branchRes.message || 'Branches could not be loaded for user assignment.',
  };
};
