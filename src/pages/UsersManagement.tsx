import React, { useState, useEffect } from 'react';
import { useAuth } from '../context/AuthContext';
import { apiRequest } from '../services/api';
import {
  ManagedUser,
  BranchOption,
  fetchManagedUsers,
  roleIdForUser,
  assignableBranches,
  validateUserEdit,
  updateUserCredentials,
} from '../services/users';
import {
  CASHIER_DISCOUNT_CAP_PERCENT,
  CASHIER_CASH_EXPENSE_MAX,
  CASHIER_CASH_EXPENSE_DAILY_MAX,
} from '../utils/policy';
import {
  ShieldCheck,
  User as UserIcon,
  Plus,
  CheckCircle,
  ArrowLeft,
  Key,
  X,
  Eye,
  EyeOff,
  AlertCircle,
  Save,
} from 'lucide-react';

interface UsersManagementProps {
  onBack: () => void;
}

export const UsersManagement: React.FC<UsersManagementProps> = ({ onBack }) => {
  const { user, currentBranch } = useAuth();
  // L-11: new-user branch defaults to the signed-in admin's branch,
  // not a hardcoded branch 1.
  const defaultBranchId = user?.branch_id || currentBranch?.id || 1;
  const [users, setUsers] = useState<ManagedUser[]>([]);
  const [branches, setBranches] = useState<BranchOption[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [listError, setListError] = useState<string | null>(null);

  // Edit User / Change Password Modal State
  const [editModalUser, setEditModalUser] = useState<ManagedUser | null>(null);
  const [editName, setEditName] = useState('');
  const [editUsername, setEditUsername] = useState('');
  const [editEmail, setEditEmail] = useState('');
  const [editRoleId, setEditRoleId] = useState(2);
  const [editBranchId, setEditBranchId] = useState(1);
  const [editStatus, setEditStatus] = useState<'active' | 'inactive'>('active');

  // Create User Modal State
  const [showCreateModal, setShowCreateModal] = useState(false);
  const [createForm, setCreateForm] = useState({
    name: '',
    username: '',
    email: '',
    password: '',
    confirmPassword: '',
    role_id: 2,
    branch_id: 1, // replaced with defaultBranchId when the modal opens
  });
  const [createError, setCreateError] = useState<string | null>(null);
  const [isCreating, setIsCreating] = useState(false);
  const [editPassword, setEditPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [isSaving, setIsSaving] = useState(false);
  const [modalError, setModalError] = useState<string | null>(null);
  const [successToast, setSuccessToast] = useState<string | null>(null);

  const fetchUsers = async () => {
    setIsLoading(true);
    const { users: loadedUsers, branches: loadedBranches, usersError, branchesError } =
      await fetchManagedUsers();
    if (loadedUsers) setUsers(loadedUsers);
    if (loadedBranches) setBranches(loadedBranches);
    setListError(usersError || branchesError);
    setIsLoading(false);
  };

  const branchOptions = (currentBranchId?: number) =>
    assignableBranches(branches, currentBranchId);

  useEffect(() => {
    fetchUsers();
  }, []);

  const openEditModal = (u: ManagedUser) => {
    setEditModalUser(u);
    setEditName(u.name);
    setEditUsername(u.username);
    setEditEmail(u.email || '');
    setEditRoleId(roleIdForUser(u));
    setEditBranchId(Number(u.branch_id) || defaultBranchId);
    setEditStatus(u.status === 'inactive' ? 'inactive' : 'active');
    setEditPassword('');
    setConfirmPassword('');
    setShowPassword(false);
    setModalError(null);
  };

  const closeEditModal = () => {
    setEditModalUser(null);
    setModalError(null);
  };

  const handleSaveCredentials = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!editModalUser) return;

    const fields = {
      name: editName,
      email: editEmail,
      role_id: editRoleId,
      branch_id: editBranchId,
      status: editStatus,
      password: editPassword,
      confirmPassword,
    };
    const validationError = validateUserEdit(fields);
    if (validationError) {
      setModalError(validationError);
      return;
    }

    setIsSaving(true);
    setModalError(null);
    const res = await updateUserCredentials(editModalUser.id, fields);
    if (res.success) {
      setSuccessToast(res.message || `User ${editUsername} updated successfully!`);
      setTimeout(() => setSuccessToast(null), 4000);
      closeEditModal();
      await fetchUsers();
    } else {
      setModalError(res.message || 'Failed to update user credentials.');
    }
    setIsSaving(false);
  };

  const handleCreateUser = async (e: React.FormEvent) => {
    e.preventDefault();
    setCreateError(null);
    if (!createForm.name.trim() || !createForm.username.trim()) {
      setCreateError('Full name and username are required.');
      return;
    }
    if (createForm.password.length < 10) {
      setCreateError('Password must be at least 10 characters long.');
      return;
    }
    if (createForm.password !== createForm.confirmPassword) {
      setCreateError('Passwords do not match. Please re-enter.');
      return;
    }
    setIsCreating(true);
    const res = await apiRequest<{ id: number; username: string }>('/api/users', {
      method: 'POST',
      body: JSON.stringify({
        name: createForm.name.trim(),
        username: createForm.username.trim(),
        email: createForm.email.trim(),
        password: createForm.password,
        role_id: createForm.role_id,
        branch_id: createForm.branch_id,
      }),
    });
    setIsCreating(false);
    if (res.success) {
      setShowCreateModal(false);
      setCreateForm({
        name: '',
        username: '',
        email: '',
        password: '',
        confirmPassword: '',
        role_id: 2,
        branch_id: defaultBranchId,
      });
      setSuccessToast(res.message || `User ${createForm.username} created successfully!`);
      setTimeout(() => setSuccessToast(null), 4000);
      await fetchUsers();
    } else {
      setCreateError(res.message || 'Failed to create user.');
    }
  };

  const handleDeactivate = async (u: ManagedUser) => {
    if (!window.confirm(`Deactivate user "${u.username}"? They will be signed out and cannot log in.`)) return;
    const res = await apiRequest(`/api/users/${u.id}`, { method: 'DELETE' });
    if (res.success) {
      setSuccessToast(res.message || `User ${u.username} deactivated.`);
      setTimeout(() => setSuccessToast(null), 4000);
      await fetchUsers();
    } else {
      setListError(res.message || 'Failed to deactivate user.');
    }
  };

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto">
      <div className="max-w-4xl mx-auto space-y-6">
        <button
          type="button"
          onClick={onBack}
          className="inline-flex items-center space-x-1 text-xs font-semibold text-stone-600 hover:text-stone-900 transition-colors"
        >
          <ArrowLeft className="w-4 h-4" />
          <span>Back to Dashboard</span>
        </button>

        <div className="flex items-center justify-between">
          <div>
            <h1 className="text-xl font-bold text-stone-900">User Accounts & Roles</h1>
            <p className="text-xs text-stone-500 mt-0.5">
              Role-Based Access Control (RBAC): Administrator vs. Cashier (Credentials & Passwords)
            </p>
          </div>
          <button
            type="button"
            onClick={() => {
              setCreateError(null);
              setCreateForm((prev) => ({ ...prev, branch_id: defaultBranchId }));
              setShowCreateModal(true);
            }}
            className="inline-flex items-center space-x-1.5 px-3.5 py-2 bg-amber-800 hover:bg-amber-900 text-white rounded-lg text-xs font-bold shadow-xs transition-colors"
          >
            <Plus className="w-4 h-4" />
            <span>Add User</span>
          </button>
        </div>

        {listError && (
          <div className="p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs flex items-center space-x-2">
            <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
            <span className="font-semibold">{listError}</span>
          </div>
        )}

        {successToast && (
          <div className="p-3.5 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs flex items-center space-x-2">
            <CheckCircle className="w-4 h-4 text-emerald-600 shrink-0" />
            <span className="font-semibold">{successToast}</span>
          </div>
        )}

        <div className="bg-white rounded-xl border border-stone-200 overflow-hidden shadow-xs">
          <div className="p-4 border-b border-stone-200 bg-stone-50/50 flex items-center justify-between">
            <span className="text-xs font-bold text-stone-700 uppercase tracking-wider">
              Configured System Users ({users.length})
            </span>
          </div>

          <div className="overflow-x-auto">
            <table className="w-full text-left text-xs border-collapse">
              <thead>
                <tr className="border-b border-stone-200 text-stone-500 uppercase tracking-wider text-[11px] bg-stone-50/30">
                  <th className="py-3 px-4 font-semibold">User</th>
                  <th className="py-3 px-4 font-semibold">Username</th>
                  <th className="py-3 px-4 font-semibold">Email</th>
                  <th className="py-3 px-4 font-semibold">Role</th>
                  <th className="py-3 px-4 font-semibold">Branch</th>
                  <th className="py-3 px-4 font-semibold">Permissions</th>
                  <th className="py-3 px-4 font-semibold text-center">Status</th>
                  <th className="py-3 px-4 font-semibold text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-stone-100">
                {!isLoading && users.length === 0 && (
                  <tr>
                    <td colSpan={8} className="py-8 text-center text-stone-400">
                      No user accounts found.
                    </td>
                  </tr>
                )}
                {users.map((u) => {
                  const isAdmin = u.role === 'ADMIN';
                  return (
                    <tr key={u.id} className="hover:bg-stone-50/70 transition-colors">
                      <td className="py-3 px-4 font-semibold text-stone-900 flex items-center space-x-2">
                        <div
                          className={`w-7 h-7 rounded-full flex items-center justify-center font-bold text-xs ${
                            isAdmin ? 'bg-amber-100 text-amber-900' : 'bg-stone-100 text-stone-900'
                          }`}
                        >
                          {u.name.charAt(0)}
                        </div>
                        <span>{u.name}</span>
                      </td>
                      <td className="py-3 px-4 font-mono text-stone-600">{u.username}</td>
                      <td className="py-3 px-4 text-stone-500">{u.email}</td>
                      <td className="py-3 px-4">
                        <span
                          className={`inline-flex items-center space-x-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold ${
                            isAdmin
                              ? 'bg-amber-100 text-amber-900 border border-amber-200'
                              : 'bg-stone-100 text-stone-900 border border-stone-200'
                          }`}
                        >
                          {isAdmin ? <ShieldCheck className="w-3 h-3" /> : <UserIcon className="w-3 h-3" />}
                          <span>{u.role}</span>
                        </span>
                      </td>
                      <td className="py-3 px-4 text-stone-600">{u.branch_name || '-'}</td>
                      <td className="py-3 px-4 text-stone-600 text-[11px]">
                        {isAdmin
                          ? 'Full access: catalog, purchases, inventory, reports, settings, audits'
                          : 'Own branch: POS, sales, customers, quotations, capped expenses'}
                      </td>
                      <td className="py-3 px-4 text-center">
                        <span
                          className={`px-2 py-0.5 rounded-full text-[11px] font-bold ${
                            u.status === 'active'
                              ? 'bg-emerald-100 text-emerald-800'
                              : 'bg-stone-200 text-stone-600'
                          }`}
                        >
                          {u.status}
                        </span>
                      </td>
                      <td className="py-3 px-4 text-right">
                        <button
                          type="button"
                          onClick={() => openEditModal(u)}
                          className="inline-flex items-center space-x-1 px-2.5 py-1 text-[11px] font-bold rounded-lg border border-stone-300 hover:bg-stone-100 text-stone-700 transition-colors"
                        >
                          <Key className="w-3 h-3 text-amber-700" />
                          <span>Edit / Password</span>
                        </button>
                        {u.status === 'active' && Number(u.id) !== Number(user?.id) && (
                          <button
                            type="button"
                            onClick={() => handleDeactivate(u)}
                            className="inline-flex items-center space-x-1 px-2.5 py-1 ml-1.5 text-[11px] font-bold rounded-lg border border-red-300 hover:bg-red-50 text-red-700 transition-colors"
                          >
                            <span>Deactivate</span>
                          </button>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </div>

        {/* Edit User Modal */}
        {editModalUser && (
          <div className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
            <div className="bg-white rounded-xl max-w-md w-full p-6 shadow-xl border border-stone-200 space-y-4">
              <div className="flex items-center justify-between border-b border-stone-100 pb-3">
                <div className="flex items-center space-x-2">
                  <Key className="w-5 h-5 text-amber-800" />
                  <h3 className="font-bold text-stone-900 text-sm">
                    Change Password & Info ({editModalUser.role})
                  </h3>
                </div>
                <button
                  type="button"
                  onClick={closeEditModal}
                  className="p-2 text-stone-400 hover:text-stone-700 rounded-lg"
                 aria-label="Close">
                  <X className="w-4 h-4" />
                </button>
              </div>

              {modalError && (
                <div className="p-3 bg-red-50 border border-red-200 rounded-lg text-xs text-red-700 flex items-center space-x-2">
                  <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
                  <span>{modalError}</span>
                </div>
              )}

              <form onSubmit={handleSaveCredentials} className="space-y-3">
                <div>
                  <label className="block text-[11px] font-semibold text-stone-700 uppercase mb-1">
                    Full Name
                  </label>
                  <input
                    type="text"
                    value={editName}
                    onChange={(e) => setEditName(e.target.value)}
                    required
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                  />
                </div>

                <div>
                  <label className="block text-[11px] font-semibold text-stone-700 uppercase mb-1">
                    Username (Login ID)
                  </label>
                  <input
                    type="text"
                    value={editUsername}
                    readOnly
                    title="Username cannot be changed"
                    className="w-full px-3 py-2 border border-stone-200 bg-stone-100 text-stone-500 rounded-lg text-xs font-mono focus:outline-none"
                  />
                  <p className="text-[11px] text-stone-400 mt-1">Username (login ID) cannot be changed.</p>
                </div>

                <div className="grid grid-cols-3 gap-3">
                  <div>
                    <label className="block text-[11px] font-semibold text-stone-700 uppercase mb-1">Role</label>
                    <select
                      value={editRoleId}
                      onChange={(e) => setEditRoleId(Number(e.target.value))}
                      className="w-full px-2 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                    >
                      <option value={1}>ADMIN</option>
                      <option value={2}>CASHIER</option>
                    </select>
                  </div>
                  <div>
                    <label className="block text-[11px] font-semibold text-stone-700 uppercase mb-1">Branch</label>
                    <select
                      value={editBranchId}
                      onChange={(e) => setEditBranchId(Number(e.target.value))}
                      className="w-full px-2 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                    >
                      {branchOptions(editBranchId).map((b) => (
                        <option key={b.id} value={b.id}>
                          {b.name}
                        </option>
                      ))}
                    </select>
                  </div>
                  <div>
                    <label className="block text-[11px] font-semibold text-stone-700 uppercase mb-1">Status</label>
                    <select
                      value={editStatus}
                      onChange={(e) => setEditStatus(e.target.value as 'active' | 'inactive')}
                      className="w-full px-2 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                    >
                      <option value="active">active</option>
                      <option value="inactive">inactive</option>
                    </select>
                  </div>
                </div>

                <div>
                  <label className="block text-[11px] font-semibold text-stone-700 uppercase mb-1">
                    Email Address
                  </label>
                  <input
                    type="email"
                    value={editEmail}
                    onChange={(e) => setEditEmail(e.target.value)}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                  />
                </div>

                <div className="pt-2 border-t border-stone-100">
                  <label className="block text-[11px] font-bold text-stone-800 uppercase mb-1">
                    New Password (نیا پاس ورڈ)
                  </label>
                  <div className="relative">
                    <input
                      type={showPassword ? 'text' : 'password'}
                      value={editPassword}
                      onChange={(e) => setEditPassword(e.target.value)}
                      placeholder="Leave blank if keeping same password"
                      aria-label="Leave blank if keeping same password"
                      className="w-full px-3 py-2 pr-9 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                    />
                    <button
                      type="button"
                      onClick={() => setShowPassword(!showPassword)}
                      className="absolute inset-y-0 right-0 pr-2.5 flex items-center text-stone-400 hover:text-stone-600"
                    >
                      {showPassword ? <EyeOff className="w-3.5 h-3.5" /> : <Eye className="w-3.5 h-3.5" />}
                    </button>
                  </div>
                </div>

                {editPassword && (
                  <div>
                    <label className="block text-[11px] font-semibold text-stone-700 uppercase mb-1">
                      Confirm New Password
                    </label>
                    <input
                      type={showPassword ? 'text' : 'password'}
                      value={confirmPassword}
                      onChange={(e) => setConfirmPassword(e.target.value)}
                      placeholder="Re-enter new password"
                      aria-label="Re-enter new password"
                      className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                    />
                  </div>
                )}

                <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
                  <button
                    type="button"
                    onClick={closeEditModal}
                    className="px-3.5 py-2 text-xs font-semibold text-stone-600 hover:text-stone-800 rounded-lg"
                  >
                    Cancel
                  </button>
                  <button
                    type="submit"
                    disabled={isSaving}
                    className="px-4 py-2 bg-amber-800 hover:bg-amber-900 text-white rounded-lg text-xs font-bold shadow-xs disabled:opacity-50 flex items-center space-x-1.5"
                  >
                    <Save className="w-3.5 h-3.5" />
                    <span>{isSaving ? 'Saving...' : 'Save Password & Details'}</span>
                  </button>
                </div>
              </form>
            </div>
          </div>
        )}

        {/* Create User Modal */}
        {showCreateModal && (
          <div className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
            <div className="bg-white rounded-xl max-w-md w-full p-6 shadow-xl border border-stone-200 space-y-4">
              <div className="flex items-center justify-between border-b border-stone-100 pb-3">
                <div className="flex items-center space-x-2">
                  <Plus className="w-5 h-5 text-amber-800" />
                  <h3 className="font-bold text-stone-900 text-sm">Add User Account</h3>
                </div>
                <button
                  type="button"
                  onClick={() => setShowCreateModal(false)}
                  className="p-2 text-stone-400 hover:text-stone-700 rounded-lg"
                >
                  <X className="w-4 h-4" />
                </button>
              </div>

              {createError && (
                <div className="p-3 bg-red-50 border border-red-200 rounded-lg text-xs text-red-700 flex items-center space-x-2">
                  <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
                  <span>{createError}</span>
                </div>
              )}

              <form onSubmit={handleCreateUser} className="space-y-3">
                <div>
                  <label className="block text-[11px] font-semibold text-stone-700 uppercase mb-1">Full Name</label>
                  <input
                    type="text"
                    value={createForm.name}
                    onChange={(e) => setCreateForm({ ...createForm, name: e.target.value })}
                    required
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                  />
                </div>
                <div>
                  <label className="block text-[11px] font-semibold text-stone-700 uppercase mb-1">
                    Username (Login ID)
                  </label>
                  <input
                    type="text"
                    value={createForm.username}
                    onChange={(e) => setCreateForm({ ...createForm, username: e.target.value })}
                    required
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-mono focus:ring-2 focus:ring-amber-600 focus:outline-none"
                  />
                </div>
                <div>
                  <label className="block text-[11px] font-semibold text-stone-700 uppercase mb-1">Email Address</label>
                  <input
                    type="email"
                    value={createForm.email}
                    onChange={(e) => setCreateForm({ ...createForm, email: e.target.value })}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                  />
                </div>
                <div className="grid grid-cols-2 gap-3">
                  <div>
                    <label className="block text-[11px] font-semibold text-stone-700 uppercase mb-1">Role</label>
                    <select
                      value={createForm.role_id}
                      onChange={(e) => setCreateForm({ ...createForm, role_id: Number(e.target.value) })}
                      className="w-full px-2 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                    >
                      <option value={1}>ADMIN</option>
                      <option value={2}>CASHIER</option>
                    </select>
                  </div>
                  <div>
                    <label className="block text-[11px] font-semibold text-stone-700 uppercase mb-1">Branch</label>
                    <select
                      value={createForm.branch_id}
                      onChange={(e) => setCreateForm({ ...createForm, branch_id: Number(e.target.value) })}
                      className="w-full px-2 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                    >
                      {branchOptions(createForm.branch_id).map((b) => (
                        <option key={b.id} value={b.id}>
                          {b.name}
                        </option>
                      ))}
                    </select>
                  </div>
                </div>
                <div>
                  <label className="block text-[11px] font-bold text-stone-800 uppercase mb-1">
                    Password (min. 10 characters)
                  </label>
                  <input
                    type="password"
                    value={createForm.password}
                    onChange={(e) => setCreateForm({ ...createForm, password: e.target.value })}
                    required
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                  />
                </div>
                <div>
                  <label className="block text-[11px] font-semibold text-stone-700 uppercase mb-1">
                    Confirm Password
                  </label>
                  <input
                    type="password"
                    value={createForm.confirmPassword}
                    onChange={(e) => setCreateForm({ ...createForm, confirmPassword: e.target.value })}
                    required
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                  />
                </div>
                <div className="flex justify-end space-x-2 pt-3 border-t border-stone-100">
                  <button
                    type="button"
                    onClick={() => setShowCreateModal(false)}
                    className="px-3.5 py-2 text-xs font-semibold text-stone-600 hover:text-stone-800 rounded-lg"
                  >
                    Cancel
                  </button>
                  <button
                    type="submit"
                    disabled={isCreating}
                    className="px-4 py-2 bg-amber-800 hover:bg-amber-900 text-white rounded-lg text-xs font-bold shadow-xs disabled:opacity-50 flex items-center space-x-1.5"
                  >
                    <Save className="w-3.5 h-3.5" />
                    <span>{isCreating ? 'Creating...' : 'Create User'}</span>
                  </button>
                </div>
              </form>
            </div>
          </div>
        )}

        {/* Role Matrix Explanation */}
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div className="bg-white p-5 rounded-xl border border-stone-200 shadow-xs">
            <div className="flex items-center space-x-2 mb-2">
              <ShieldCheck className="w-4 h-4 text-amber-700" />
              <h3 className="font-bold text-stone-900 text-sm">ADMINISTRATOR (Owner)</h3>
            </div>
            <ul className="text-xs text-stone-600 space-y-1.5 list-disc list-inside">
              <li>Full access to Product Catalog & Purchase Pricing</li>
              <li>Inventory Stock Valuation & Physical Adjustments</li>
              <li>Supplier and Customer Credit/Due Ledgers</li>
              <li>Store Operating Expenses & Dynamic Profit & Loss</li>
              <li>Zakat Calculation Engine & Nisab Thresholds</li>
              <li>Store Settings & Security Audit Logs</li>
            </ul>
          </div>

          <div className="bg-white p-5 rounded-xl border border-stone-200 shadow-xs">
            <div className="flex items-center space-x-2 mb-2">
              <UserIcon className="w-4 h-4 text-stone-700" />
              <h3 className="font-bold text-stone-900 text-sm">CASHIER (Counter Staff)</h3>
            </div>
            <ul className="text-xs text-stone-600 space-y-1.5 list-disc list-inside">
              <li>POS checkout, product search & barcode scanning (own branch)</li>
              <li>Sales register, customer khata and quotations (own branch)</li>
              <li>Thermal & A4 invoice printing; cash drawer shift</li>
              <li>Caps: discount max {CASHIER_DISCOUNT_CAP_PERCENT}%, retail price only, no loading fee or void</li>
              <li>Cash expenses max Rs. {CASHIER_CASH_EXPENSE_MAX.toLocaleString()} per entry and Rs. {CASHIER_CASH_EXPENSE_DAILY_MAX.toLocaleString()} per day</li>
              <li>Blocked from: profit, purchase/supplier costs, settings, audits</li>
            </ul>
          </div>
        </div>
      </div>
    </div>
  );
};
