import React, { useState, useEffect, useRef } from 'react';
import { useAuth } from '../context/AuthContext';
import { apiRequest } from '../services/api';
import { Category, Subcategory } from '../types';
import {
  Layers,
  ArrowLeft,
  Plus,
  Edit2,
  Trash2,
  X,
  Package,
  RefreshCw,
} from 'lucide-react';

interface CategoriesProps {
  onBack?: () => void;
}

export const Categories: React.FC<CategoriesProps> = ({ onBack }) => {
  const { user } = useAuth();
  const isAdmin = user?.role === 'ADMIN';

  const [categories, setCategories] = useState<Category[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [alert, setAlert] = useState<{ type: 'success' | 'error'; text: string } | null>(null);

  // Category Modal
  const [isCatModalOpen, setIsCatModalOpen] = useState(false);
  const [editingCat, setEditingCat] = useState<Category | null>(null);
  const [catForm, setCatForm] = useState({ name: '', code: '', description: '' });
  // L-11: double-submit guards + errors INSIDE the modal (the page-level
  // alert sits behind the modal overlay, so a failed save looked silent).
  const [isSavingCat, setIsSavingCat] = useState(false);
  const [catModalError, setCatModalError] = useState('');
  const [catFieldErrors, setCatFieldErrors] = useState<Record<string, string>>({});
  const savingCatRef = useRef(false);

  // Subcategory Modal
  const [isSubModalOpen, setIsSubModalOpen] = useState(false);
  const [parentCatId, setParentCatId] = useState<number | null>(null);
  const [subName, setSubName] = useState('');
  const [isSavingSub, setIsSavingSub] = useState(false);
  const [subModalError, setSubModalError] = useState('');
  const [subFieldError, setSubFieldError] = useState('');
  const savingSubRef = useRef(false);

  const failCatField = (id: string, message: string) => {
    setCatFieldErrors({ [id]: message });
    setCatModalError(message);
    requestAnimationFrame(() => document.getElementById(id)?.focus());
  };

  const fetchCategories = async () => {
    setIsLoading(true);
    try {
      const res = await apiRequest<Category[]>('/api/categories');
      if (res.success && res.data) {
        setCategories(res.data);
        setLoadError(null);
      } else {
        setLoadError(res.message || 'Failed to load categories.');
      }
    } catch (err) {
      console.error('Error fetching categories:', err);
      setLoadError('Failed to load categories. Please try again.');
    } finally {
      setIsLoading(false);
    }
  };

  useEffect(() => {
    fetchCategories();
  }, []);

  const handleOpenCatModal = (cat?: Category) => {
    if (cat) {
      setEditingCat(cat);
      setCatForm({ name: cat.name, code: cat.code, description: cat.description || '' });
    } else {
      setEditingCat(null);
      setCatForm({ name: '', code: '', description: '' });
    }
    setCatModalError('');
    setCatFieldErrors({});
    setIsCatModalOpen(true);
    setAlert(null);
  };

  const handleSaveCategory = async (e: React.FormEvent) => {
    e.preventDefault();
    if (savingCatRef.current) return; // double-submit guard
    if (!catForm.name.trim()) { failCatField('category-name', 'Category name is required.'); return; }
    if (!catForm.code.trim()) { failCatField('category-code', 'Category code is required.'); return; }
    savingCatRef.current = true;
    setIsSavingCat(true);
    setCatModalError('');
    setCatFieldErrors({});
    try {
      const endpoint = editingCat ? `/api/categories/${editingCat.id}` : '/api/categories';
      const method = editingCat ? 'PUT' : 'POST';
      const res = await apiRequest(endpoint, {
        method,
        body: JSON.stringify({
          name: catForm.name.trim(),
          code: catForm.code.trim().toUpperCase(),
          description: catForm.description.trim(),
        }),
      });
      if (res.success) {
        setAlert({
          type: 'success',
          text: editingCat ? 'Category updated successfully.' : 'Category created successfully.',
        });
        setIsCatModalOpen(false);
        fetchCategories();
      } else {
        // Inline in the modal, where the user is looking.
        setCatModalError(res.message || 'Failed to save category.');
      }
    } catch (err) {
      console.error('Error saving category:', err);
      setCatModalError('Failed to save category. Please try again.');
    } finally {
      savingCatRef.current = false;
      setIsSavingCat(false);
    }
  };

  const handleDeleteCategory = async (cat: Category) => {
    if (!window.confirm(`Are you sure you want to delete category "${cat.name}"?`)) return;

    const res = await apiRequest(`/api/categories/${cat.id}`, { method: 'DELETE' });
    if (res.success) {
      setAlert({ type: 'success', text: 'Category deleted successfully.' });
      fetchCategories();
    } else {
      setAlert({ type: 'error', text: res.message || 'Failed to delete category.' });
    }
  };

  const handleOpenSubModal = (categoryId: number) => {
    setParentCatId(categoryId);
    setSubName('');
    setSubModalError('');
    setSubFieldError('');
    setIsSubModalOpen(true);
    setAlert(null);
  };

  const handleSaveSubcategory = async (e: React.FormEvent) => {
    e.preventDefault();
    if (savingSubRef.current) return; // double-submit guard
    if (!parentCatId) { setSubModalError('No category selected. Close this and try again.'); return; }
    if (!subName.trim()) {
      setSubFieldError('Subcategory name is required.');
      setSubModalError('Subcategory name is required.');
      requestAnimationFrame(() => document.getElementById('subcategory-name')?.focus());
      return;
    }
    savingSubRef.current = true;
    setIsSavingSub(true);
    setSubModalError('');
    setSubFieldError('');
    try {
      const res = await apiRequest(`/api/categories/${parentCatId}/subcategories`, {
        method: 'POST',
        body: JSON.stringify({ name: subName.trim() }),
      });
      if (res.success) {
        setAlert({ type: 'success', text: 'Subcategory added successfully.' });
        setIsSubModalOpen(false);
        fetchCategories();
      } else {
        setSubModalError(res.message || 'Failed to add subcategory.');
      }
    } catch (err) {
      console.error('Error adding subcategory:', err);
      setSubModalError('Failed to add subcategory. Please try again.');
    } finally {
      savingSubRef.current = false;
      setIsSavingSub(false);
    }
  };

  const handleDeleteSubcategory = async (sub: Subcategory) => {
    if (!window.confirm(`Delete subcategory "${sub.name}"?`)) return;

    const res = await apiRequest(`/api/categories/subcategories/${sub.id}`, { method: 'DELETE' });
    if (res.success) {
      setAlert({ type: 'success', text: 'Subcategory deleted.' });
      fetchCategories();
    } else {
      setAlert({ type: 'error', text: res.message || 'Failed to delete subcategory.' });
    }
  };

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6">
      {/* Top Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          {onBack && (
            <button
              type="button"
              onClick={onBack}
              className="mb-1 inline-flex items-center space-x-1 text-xs font-semibold text-amber-800 hover:text-amber-950"
            >
              <ArrowLeft className="w-3.5 h-3.5" />
              <span>Back to Products</span>
            </button>
          )}
          <h1 className="text-xl font-bold text-stone-900 tracking-tight flex items-center space-x-2">
            <span>Category & Subcategory Hierarchy</span>
          </h1>
          <p className="text-xs text-stone-500 mt-0.5">
            Organize hardware, sanitary fittings, pipes, tools, and building material departments
          </p>
        </div>

        {isAdmin && (
          <button
            type="button"
            onClick={() => handleOpenCatModal()}
            className="flex items-center space-x-1.5 px-4 py-2 bg-amber-800 hover:bg-amber-900 text-white rounded-lg text-xs font-semibold shadow-xs transition-colors"
          >
            <Plus className="w-4 h-4" />
            <span>Add Category</span>
          </button>
        )}
      </div>

      {alert && (
        <div
          className={`p-3 rounded-lg text-xs flex items-center justify-between ${
            alert.type === 'success'
              ? 'bg-emerald-50 text-emerald-800 border border-emerald-200'
              : 'bg-red-50 text-red-800 border border-red-200'
          }`}
        >
          <span>{alert.text}</span>
          <button type="button" onClick={() => setAlert(null)} className="text-stone-400 hover:text-stone-600">
            &times;
          </button>
        </div>
      )}

      {loadError && (
        <div
          role="alert"
          className="p-3 rounded-lg text-xs flex items-center justify-between gap-3 bg-red-50 text-red-800 border border-red-200"
        >
          <span>
            <strong>Could not load categories:</strong> {loadError} The list below may be empty or
            out of date — this does not mean there are no categories.
          </span>
          <button
            type="button"
            onClick={fetchCategories}
            disabled={isLoading}
            className="inline-flex items-center space-x-1 px-3 py-1.5 bg-red-700 hover:bg-red-800 disabled:opacity-50 text-white rounded-lg font-bold shrink-0"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${isLoading ? 'animate-spin' : ''}`} />
            <span>Retry</span>
          </button>
        </div>
      )}

      {isLoading && categories.length === 0 && (
        <div className="py-12 text-center text-xs text-stone-400">Loading categories…</div>
      )}

      {!isLoading && !loadError && categories.length === 0 && (
        <div className="py-12 text-center text-xs text-stone-400 bg-white rounded-xl border border-stone-200">
          No categories yet.{isAdmin ? ' Use “Add Category” above to create the first one.' : ''}
        </div>
      )}

      {/* Categories Cards List */}
      <div className="grid grid-cols-1 md:grid-cols-2 gap-5">
        {categories.map((cat) => (
          <div
            key={cat.id}
            className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden flex flex-col justify-between"
          >
            {/* Category Header */}
            <div className="p-5 border-b border-stone-100 bg-stone-50/40 flex items-start justify-between">
              <div className="flex items-start space-x-3">
                <div className="w-10 h-10 rounded-xl bg-amber-100 text-amber-900 flex items-center justify-center font-bold shrink-0">
                  <Layers className="w-5 h-5" />
                </div>
                <div>
                  <div className="flex items-center space-x-2">
                    <h3 className="font-bold text-stone-900 text-sm">{cat.name}</h3>
                    <span className="px-2 py-0.5 rounded text-[11px] font-mono font-bold bg-amber-50 text-amber-800 border border-amber-200">
                      {cat.code}
                    </span>
                  </div>
                  <p className="text-xs text-stone-500 mt-1">{cat.description || 'No description provided.'}</p>
                </div>
              </div>

              {isAdmin && (
                <div className="flex items-center space-x-1">
                  <button
                    type="button"
                    onClick={() => handleOpenCatModal(cat)}
                    className="p-2 text-stone-400 hover:text-stone-800 hover:bg-stone-100 rounded transition-colors"
                    title="Edit Category"
                  >
                    <Edit2 className="w-3.5 h-3.5" />
                  </button>
                  <button
                    type="button"
                    onClick={() => handleDeleteCategory(cat)}
                    className="p-2 text-red-400 hover:text-red-700 hover:bg-red-50 rounded transition-colors"
                    title="Delete Category"
                  >
                    <Trash2 className="w-3.5 h-3.5" />
                  </button>
                </div>
              )}
            </div>

            {/* Subcategories Container */}
            <div className="p-5 flex-1 space-y-3">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold uppercase tracking-wider text-stone-500">
                  Subcategories ({cat.subcategories?.length || 0})
                </span>
                {isAdmin && (
                  <button
                    type="button"
                    onClick={() => handleOpenSubModal(cat.id)}
                    className="text-[11px] text-amber-700 hover:text-amber-900 font-semibold flex items-center space-x-1"
                  >
                    <Plus className="w-3 h-3" />
                    <span>Add Subcategory</span>
                  </button>
                )}
              </div>

              {(!cat.subcategories || cat.subcategories.length === 0) ? (
                <p className="text-xs text-stone-400 italic py-2">No subcategories created yet.</p>
              ) : (
                <div className="flex flex-wrap gap-2 pt-1">
                  {cat.subcategories.map((sub) => (
                    <div
                      key={sub.id}
                      className="group inline-flex items-center space-x-2 px-3 py-1.5 rounded-lg bg-stone-50 border border-stone-200 text-xs font-medium text-stone-700 hover:bg-stone-100 transition-colors"
                    >
                      <span>{sub.name}</span>
                      {isAdmin && (
                        <button
                          type="button"
                          onClick={() => handleDeleteSubcategory(sub)}
                          className="opacity-40 group-hover:opacity-100 text-stone-400 hover:text-red-600 transition-all"
                          title="Remove subcategory"
                        >
                          &times;
                        </button>
                      )}
                    </div>
                  ))}
                </div>
              )}
            </div>

            {/* Category Footer Summary */}
            <div className="px-5 py-3 border-t border-stone-100 bg-stone-50/70 flex items-center justify-between text-xs text-stone-500">
              <div className="flex items-center space-x-1.5">
                <Package className="w-3.5 h-3.5 text-stone-400" />
                <span>
                  <strong className="text-stone-800">{cat.products_count || 0}</strong> Active Products
                </span>
              </div>
              <span className="text-[11px] text-stone-400 font-mono">ID #{cat.id}</span>
            </div>
          </div>
        ))}
      </div>

      {/* Category Modal */}
      {isCatModalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/50 backdrop-blur-xs p-4">
          <div className="bg-white rounded-2xl border border-stone-200 shadow-xl w-full max-w-md overflow-hidden animate-in fade-in zoom-in-95 duration-150">
            <div className="px-6 py-4 border-b border-stone-200 flex items-center justify-between bg-stone-50">
              <h2 className="text-base font-bold text-stone-900">
                {editingCat ? `Edit Category: ${editingCat.name}` : 'Create New Category'}
              </h2>
              <button
                type="button"
                disabled={isSavingCat}
                onClick={() => setIsCatModalOpen(false)}
                className="text-stone-400 hover:text-stone-600 disabled:opacity-40"
                aria-label="Close"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <form onSubmit={handleSaveCategory} noValidate className="p-6 space-y-4">
              {catModalError && (
                <div role="alert" className="p-3 bg-red-50 border border-red-200 rounded-lg text-xs font-semibold text-red-800">
                  {catModalError}
                </div>
              )}
              <div>
                <label htmlFor="category-name" className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                  Category Name <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="category-name"
                  type="text"
                  required
                  aria-invalid={!!catFieldErrors['category-name']}
                  value={catForm.name}
                  onChange={(e) => { setCatFieldErrors({}); setCatForm({ ...catForm, name: e.target.value }); }}
                  placeholder="e.g. Sanitary & Ceramic"
                  className={`w-full px-3 py-2 border rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none ${catFieldErrors['category-name'] ? 'border-rose-500 ring-2 ring-rose-200' : 'border-stone-300'}`}
                />
                {catFieldErrors['category-name'] && (
                  <p role="alert" className="mt-1 text-xs font-bold text-rose-700">{catFieldErrors['category-name']}</p>
                )}
              </div>

              <div>
                <label htmlFor="category-code" className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                  Unique Code / Prefix (3-6 Chars) <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="category-code"
                  type="text"
                  required
                  aria-invalid={!!catFieldErrors['category-code']}
                  value={catForm.code}
                  onChange={(e) => { setCatFieldErrors({}); setCatForm({ ...catForm, code: e.target.value.toUpperCase() }); }}
                  placeholder="e.g. SNT or PPR"
                  className={`w-full px-3 py-2 border rounded-lg text-xs font-mono uppercase focus:ring-2 focus:ring-amber-600 focus:outline-none ${catFieldErrors['category-code'] ? 'border-rose-500 ring-2 ring-rose-200' : 'border-stone-300'}`}
                />
                {catFieldErrors['category-code'] && (
                  <p role="alert" className="mt-1 text-xs font-bold text-rose-700">{catFieldErrors['category-code']}</p>
                )}
              </div>

              <div>
                <label className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                  Description
                </label>
                <textarea
                  rows={2}
                  value={catForm.description}
                  onChange={(e) => setCatForm({ ...catForm, description: e.target.value })}
                  placeholder="Department details..."
                  aria-label="Department details"
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none"
                />
              </div>

              <div className="pt-3 border-t border-stone-200 flex items-center justify-end space-x-2">
                <button
                  type="button"
                  disabled={isSavingCat}
                  onClick={() => setIsCatModalOpen(false)}
                  className="px-4 py-2 border border-stone-300 rounded-lg text-xs font-semibold text-stone-700 hover:bg-stone-50 disabled:opacity-40"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isSavingCat}
                  className="px-4 py-2 bg-amber-800 hover:bg-amber-900 disabled:opacity-50 text-white rounded-lg text-xs font-semibold shadow-xs"
                >
                  {isSavingCat ? 'Saving...' : 'Save Category'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Subcategory Modal */}
      {isSubModalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-stone-900/50 backdrop-blur-xs p-4">
          <div className="bg-white rounded-2xl border border-stone-200 shadow-xl w-full max-w-sm overflow-hidden animate-in fade-in zoom-in-95 duration-150">
            <div className="px-6 py-4 border-b border-stone-200 flex items-center justify-between bg-stone-50">
              <h2 className="text-sm font-bold text-stone-900">Add Subcategory</h2>
              <button
                type="button"
                disabled={isSavingSub}
                onClick={() => setIsSubModalOpen(false)}
                className="text-stone-400 hover:text-stone-600 disabled:opacity-40"
                aria-label="Close"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <form onSubmit={handleSaveSubcategory} noValidate className="p-6 space-y-4">
              {subModalError && (
                <div role="alert" className="p-3 bg-red-50 border border-red-200 rounded-lg text-xs font-semibold text-red-800">
                  {subModalError}
                </div>
              )}
              <div>
                <label htmlFor="subcategory-name" className="block text-xs font-semibold text-stone-700 uppercase tracking-wider mb-1">
                  Subcategory Name <span className="text-rose-600 font-black">*</span>
                </label>
                <input
                  id="subcategory-name"
                  type="text"
                  required
                  aria-invalid={!!subFieldError}
                  value={subName}
                  onChange={(e) => { setSubFieldError(''); setSubName(e.target.value); }}
                  placeholder="e.g. Elbows & Tees, Brass Bib Cocks"
                  className={`w-full px-3 py-2 border rounded-lg text-xs focus:ring-2 focus:ring-amber-600 focus:outline-none ${subFieldError ? 'border-rose-500 ring-2 ring-rose-200' : 'border-stone-300'}`}
                />
                {subFieldError && (
                  <p role="alert" className="mt-1 text-xs font-bold text-rose-700">{subFieldError}</p>
                )}
              </div>

              <div className="pt-3 border-t border-stone-200 flex items-center justify-end space-x-2">
                <button
                  type="button"
                  disabled={isSavingSub}
                  onClick={() => setIsSubModalOpen(false)}
                  className="px-4 py-2 border border-stone-300 rounded-lg text-xs font-semibold text-stone-700 hover:bg-stone-50 disabled:opacity-40"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={isSavingSub}
                  className="px-4 py-2 bg-amber-800 hover:bg-amber-900 disabled:opacity-50 text-white rounded-lg text-xs font-semibold shadow-xs"
                >
                  {isSavingSub ? 'Adding...' : 'Add Subcategory'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
};
