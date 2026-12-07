'use client';

import * as React from 'react';
import { useState, useEffect, useMemo } from 'react';
import Link from 'next/link';
import { toast } from 'sonner';
import { useStore } from '../context/StoreContext';

export interface ProductSpecItem {
  label: string;
  value: string;
}

export interface ProductRecord {
  id: string;
  sku?: string;
  title: string;
  brand: string;
  category: string;
  categoryName?: string;
  type?: 'physical' | 'digital';
  priceNgn: number;
  oldPriceNgn?: number | null;
  image: string;
  gallery?: string[];
  storeName?: string;
  stockLeft: number;
  description?: string;
  highlights?: string[];
  specs?: ProductSpecItem[];
  boxContents?: string[];
  isPreorder?: boolean;
  preorderNote?: string | null;
  variants?: { colors?: string[]; sizes?: string[]; specs?: string[] } | any;
}

interface AddProductPanelProps {
  id?: string;
  editingProduct?: ProductRecord | null;
  onCancelEdit?: () => void;
  onProductCreated?: (product: ProductRecord) => void;
  onProductUpdated?: () => void;
  showListingsSidebar?: boolean;
}

function getCsrfTokenFromCookie(): string | undefined {
  if (typeof document === 'undefined') return undefined;
  const match = document.cookie.match(/(?:^|;\s*)manga_csrf=([^;]+)/);
  return match ? decodeURIComponent(match[1]) : undefined;
}

const CATEGORIES = [
  { slug: 'computing', label: 'Phones & Computing' },
  { slug: 'electronics', label: 'Electronics & Audio' },
  { slug: 'fashion', label: 'Fashion & Streetwear' },
  { slug: 'home', label: 'Home & Appliances' },
  { slug: 'digital', label: 'Software & Digital Assets' },
];

export function AddProductPanel({
  id = 'add-product',
  editingProduct = null,
  onCancelEdit,
  onProductCreated,
  onProductUpdated,
  showListingsSidebar = true,
}: AddProductPanelProps) {
  const { user } = useStore();
  const isEditing = Boolean(editingProduct?.id);

  const [title, setTitle] = useState('');
  const [category, setCategory] = useState('computing');
  const [productType, setProductType] = useState<'physical' | 'digital'>('physical');
  const [brand, setBrand] = useState('');
  const [priceNgn, setPriceNgn] = useState('');
  const [oldPriceNgn, setOldPriceNgn] = useState('');
  const [stockLeft, setStockLeft] = useState('25');
  const [description, setDescription] = useState('');

  // Rich Zavora-style product attributes (No AI)
  const [gallery, setGallery] = useState<string[]>([]);
  const [featuredImage, setFeaturedImage] = useState('');
  const [imageUrlInput, setImageUrlInput] = useState('');
  const [highlightsText, setHighlightsText] = useState('');
  const [boxContentsText, setBoxContentsText] = useState('');
  const [specs, setSpecs] = useState<ProductSpecItem[]>([{ label: '', value: '' }]);
  const [hasVariants, setHasVariants] = useState(false);
  const [variantColors, setVariantColors] = useState('');
  const [variantSizes, setVariantSizes] = useState('');
  const [variantSpecs, setVariantSpecs] = useState('');
  const [isPreorder, setIsPreorder] = useState(false);
  const [preorderNote, setPreorderNote] = useState('Ships within 5-7 business days');

  const [uploadingImage, setUploadingImage] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [recentProducts, setRecentProducts] = useState<ProductRecord[]>([]);
  const [loadingProducts, setLoadingProducts] = useState(false);

  useEffect(() => {
    if (editingProduct) {
      setTitle(editingProduct.title || '');
      setCategory(editingProduct.category || 'computing');
      setProductType(editingProduct.type === 'digital' ? 'digital' : 'physical');
      setBrand(editingProduct.brand || '');
      setPriceNgn(String(editingProduct.priceNgn || ''));
      setOldPriceNgn(editingProduct.oldPriceNgn ? String(editingProduct.oldPriceNgn) : '');
      setStockLeft(String(editingProduct.stockLeft ?? 25));
      setDescription(editingProduct.description || '');
      const gal = Array.isArray(editingProduct.gallery) && editingProduct.gallery.length > 0
        ? editingProduct.gallery
        : editingProduct.image
        ? [editingProduct.image]
        : [];
      setGallery(gal);
      setFeaturedImage(editingProduct.image || gal[0] || '');
      setHighlightsText(Array.isArray(editingProduct.highlights) ? editingProduct.highlights.join('\n') : '');
      setBoxContentsText(Array.isArray(editingProduct.boxContents) ? editingProduct.boxContents.join('\n') : '');
      setSpecs(
        Array.isArray(editingProduct.specs) && editingProduct.specs.length > 0
          ? editingProduct.specs
          : [{ label: '', value: '' }]
      );
      const vars = editingProduct.variants || {};
      const cols = Array.isArray(vars.colors) ? vars.colors.join(', ') : '';
      const szs = Array.isArray(vars.sizes) ? vars.sizes.join(', ') : '';
      const spcs = Array.isArray(vars.specs) ? vars.specs.join(', ') : '';
      setHasVariants(Boolean(cols || szs || spcs));
      setVariantColors(cols);
      setVariantSizes(szs);
      setVariantSpecs(spcs);
      setIsPreorder(Boolean(editingProduct.isPreorder));
      setPreorderNote(editingProduct.preorderNote || 'Ships within 5-7 business days');
    }
  }, [editingProduct]);

  const loadProducts = async () => {
    if (!showListingsSidebar) return;
    setLoadingProducts(true);
    try {
      const res = await fetch('/api/products?limit=12');
      const data = await res.json();
      if (Array.isArray(data?.items)) {
        setRecentProducts(data.items);
      }
    } catch {
    } finally {
      setLoadingProducts(false);
    }
  };

  useEffect(() => {
    loadProducts();
  }, [showListingsSidebar]);

  const discountPct = useMemo(() => {
    const p = Number(priceNgn);
    const oldP = Number(oldPriceNgn);
    if (p > 0 && oldP > p) {
      return Math.round(((oldP - p) / oldP) * 100);
    }
    return 0;
  }, [priceNgn, oldPriceNgn]);

  const gs1Status = useMemo(() => {
    const len = title.trim().length;
    if (len === 0) return { label: 'Needs 60-90 chars', color: 'text-[#78716C]' };
    if (len < 30) return { label: 'Too short — include Brand + Model + Key Spec', color: 'text-amber-600' };
    if (len <= 90) return { label: 'Optimal GS1 title length', color: 'text-emerald-600' };
    return { label: 'Slightly long — keep under 90 chars', color: 'text-amber-600' };
  }, [title]);

  const authHeaders = (): Record<string, string> => {
    const headers: Record<string, string> = {};
    const csrf = getCsrfTokenFromCookie();
    if (csrf) headers['x-csrf-token'] = csrf;
    if (user?.token) headers['Authorization'] = `Bearer ${user.token}`;
    return headers;
  };

  const handleMultiImageUpload = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const files = e.target.files;
    if (!files || files.length === 0) return;

    setUploadingImage(true);
    setError(null);
    try {
      const uploadedUrls: string[] = [];
      for (let i = 0; i < files.length; i++) {
        const formData = new FormData();
        formData.append('file', files[i]);
        const res = await fetch('/api/upload', {
          method: 'POST',
          headers: authHeaders(),
          body: formData,
        });
        const data = await res.json();
        if (!res.ok || !data.success || !data.url) {
          throw new Error(data.message || `Failed to upload ${files[i].name}`);
        }
        uploadedUrls.push(data.url);
      }

      setGallery((prev) => {
        const merged = Array.from(new Set([...prev, ...uploadedUrls]));
        if (!featuredImage && merged.length > 0) {
          setFeaturedImage(merged[0]);
        }
        return merged;
      });
      toast.success(`${uploadedUrls.length} product image${uploadedUrls.length > 1 ? 's' : ''} uploaded and verified.`);
    } catch (err: any) {
      const msg = err.message || 'Unable to upload image.';
      setError(msg);
      toast.error(msg);
    } finally {
      setUploadingImage(false);
      e.target.value = '';
    }
  };

  const addImageUrl = () => {
    const clean = imageUrlInput.trim();
    if (!clean) return;
    setGallery((prev) => {
      const merged = Array.from(new Set([...prev, clean]));
      if (!featuredImage) setFeaturedImage(clean);
      return merged;
    });
    setImageUrlInput('');
  };

  const removeGalleryImage = (url: string) => {
    setGallery((prev) => {
      const next = prev.filter((item) => item !== url);
      if (featuredImage === url) {
        setFeaturedImage(next[0] || '');
      }
      return next;
    });
  };

  const resetForm = () => {
    setTitle('');
    setBrand('');
    setPriceNgn('');
    setOldPriceNgn('');
    setStockLeft('25');
    setDescription('');
    setGallery([]);
    setFeaturedImage('');
    setImageUrlInput('');
    setHighlightsText('');
    setBoxContentsText('');
    setSpecs([{ label: '', value: '' }]);
    setHasVariants(false);
    setVariantColors('');
    setVariantSizes('');
    setVariantSpecs('');
    setIsPreorder(false);
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setSubmitting(true);

    const parsedHighlights = highlightsText
      .split('\n')
      .map((s) => s.trim())
      .filter(Boolean);
    const parsedBox = boxContentsText
      .split('\n')
      .map((s) => s.trim())
      .filter(Boolean);
    const parsedSpecs = specs.filter((s) => s.label.trim() && s.value.trim());
    const variantsPayload = hasVariants
      ? {
          colors: variantColors.split(',').map((s) => s.trim()).filter(Boolean),
          sizes: variantSizes.split(',').map((s) => s.trim()).filter(Boolean),
          specs: variantSpecs.split(',').map((s) => s.trim()).filter(Boolean),
        }
      : {};

    const orderedGallery = featuredImage
      ? [featuredImage, ...gallery.filter((u) => u !== featuredImage)]
      : gallery;

    const payload = {
      title,
      category,
      type: productType,
      brand: brand.trim() || 'Generic',
      priceNgn: Number(priceNgn),
      oldPriceNgn: oldPriceNgn ? Number(oldPriceNgn) : null,
      stockLeft: Number(stockLeft || 25),
      imageUrl: featuredImage || orderedGallery[0] || '',
      gallery: orderedGallery,
      description: description.trim(),
      highlights: parsedHighlights,
      specs: parsedSpecs,
      boxContents: parsedBox,
      isPreorder,
      preorderNote: isPreorder ? preorderNote.trim() : null,
      variants: variantsPayload,
    };

    try {
      const endpoint = isEditing && editingProduct ? `/api/products/${editingProduct.id}` : '/api/products';
      const method = isEditing ? 'PATCH' : 'POST';
      const res = await fetch(endpoint, {
        method,
        headers: {
          'Content-Type': 'application/json',
          ...authHeaders(),
        },
        body: JSON.stringify(payload),
      });

      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Failed to save product.');
      }

      toast.success(data.message || (isEditing ? 'Product updated!' : 'Product published to the marketplace!'));
      if (isEditing) {
        onProductUpdated?.();
      } else {
        resetForm();
        if (data.product) {
          setRecentProducts((prev) => [data.product, ...prev]);
          onProductCreated?.(data.product);
        } else {
          loadProducts();
        }
      }
    } catch (err: any) {
      const msg = err.message || 'Failed to save product.';
      setError(msg);
      toast.error(msg);
    } finally {
      setSubmitting(false);
    }
  };

  const previewImg = featuredImage || gallery[0] || 'https://images.unsplash.com/photo-1505740420928-5e560c06d30e?auto=format&fit=crop&w=900&q=85';

  return (
    <div id={id} className="grid grid-cols-1 lg:grid-cols-12 gap-6">
      <div className="lg:col-span-8 space-y-5">
        <div className="bg-white rounded-3xl border border-[#E7D5BC] shadow-xs p-6 sm:p-7">
          <div className="flex flex-wrap items-center justify-between gap-3 mb-5 pb-4 border-b border-[#E7D5BC]/70">
            <div>
              <h3 className="text-base font-black text-[#1D1917] flex items-center gap-2">
                <i className={`fas ${isEditing ? 'fa-pen-to-square' : 'fa-plus-circle'} text-[#B5532E]`}></i>
                <span>{isEditing ? 'Edit Product Listing' : 'Add New Product to Marketplace'}</span>
              </h3>
              <p className="text-xs text-[#78716C] mt-0.5">
                Configure GS1 title, Naira pricing, multi-image gallery, stock units, variants, and specs.
              </p>
            </div>
            <div className="flex items-center gap-2">
              {isEditing && onCancelEdit && (
                <button
                  type="button"
                  onClick={onCancelEdit}
                  className="px-3 py-1.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] text-xs font-bold text-[#1D1917] cursor-pointer"
                >
                  Cancel Edit
                </button>
              )}
              <Link href="/shop" className="text-xs font-bold text-[#B5532E] hover:underline whitespace-nowrap">
                View Shop &rarr;
              </Link>
            </div>
          </div>

          {error && (
            <div className="mb-5 p-3.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs font-medium flex items-center gap-2">
              <i className="fas fa-circle-exclamation shrink-0"></i>
              <span>{error}</span>
            </div>
          )}

          <form onSubmit={handleSubmit} className="space-y-6">
            {/* Section 1: Title & Taxonomy */}
            <div className="p-4 sm:p-5 rounded-2xl bg-[#FAF7F2] border border-[#E7D5BC]/80 space-y-4">
              <div className="flex items-center justify-between">
                <span className="text-xs font-black uppercase tracking-wider text-[#1D1917]">
                  1. Product Title &amp; Taxonomy
                </span>
                <span className={`text-[11px] font-mono font-bold ${gs1Status.color}`}>
                  {title.trim().length} / 90 chars
                </span>
              </div>

              <div>
                <label className="block text-xs font-bold text-[#1D1917] mb-1">Product Title *</label>
                <input
                  type="text"
                  required
                  value={title}
                  onChange={(e) => setTitle(e.target.value)}
                  placeholder="e.g., Sony WH-1000XM5 Wireless Active Noise Canceling Headphones — Midnight Black"
                  className="w-full px-3.5 py-2.5 rounded-xl bg-white border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-sm font-medium"
                />
                <div className="flex flex-wrap items-center justify-between gap-2 mt-1 text-[11px] text-[#78716C]">
                  <span>Formula: [Brand] + [Model] + [Key Feature] + [Color/Spec]</span>
                  <span className={`font-semibold ${gs1Status.color}`}>{gs1Status.label}</span>
                </div>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Category *</label>
                  <select
                    value={category}
                    onChange={(e) => {
                      const val = e.target.value;
                      setCategory(val);
                      if (val === 'digital') setProductType('digital');
                    }}
                    className="w-full px-3 py-2.5 rounded-xl bg-white border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-xs font-semibold"
                  >
                    {CATEGORIES.map((c) => (
                      <option key={c.slug} value={c.slug}>
                        {c.label}
                      </option>
                    ))}
                  </select>
                </div>

                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Classification</label>
                  <select
                    value={productType}
                    onChange={(e) => setProductType(e.target.value === 'digital' ? 'digital' : 'physical')}
                    className="w-full px-3 py-2.5 rounded-xl bg-white border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-xs font-semibold"
                  >
                    <option value="physical">Physical (Requires Delivery)</option>
                    <option value="digital">Digital (Instant Delivery)</option>
                  </select>
                </div>

                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Brand</label>
                  <input
                    type="text"
                    value={brand}
                    onChange={(e) => setBrand(e.target.value)}
                    placeholder="e.g., Apple, Samsung, Oraimo"
                    className="w-full px-3 py-2.5 rounded-xl bg-white border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-xs"
                  />
                </div>
              </div>
            </div>

            {/* Section 2: Pricing & Inventory */}
            <div className="p-4 sm:p-5 rounded-2xl bg-[#FAF7F2] border border-[#E7D5BC]/80 space-y-4">
              <div className="flex items-center justify-between">
                <span className="text-xs font-black uppercase tracking-wider text-[#1D1917]">
                  2. Pricing &amp; Inventory Stock
                </span>
                {discountPct > 0 && (
                  <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-emerald-100 text-emerald-800 border border-emerald-200">
                    {discountPct}% OFF
                  </span>
                )}
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Selling Price (₦) *</label>
                  <input
                    type="number"
                    min="1"
                    required
                    value={priceNgn}
                    onChange={(e) => setPriceNgn(e.target.value)}
                    placeholder="45000"
                    className="w-full px-3.5 py-2.5 rounded-xl bg-white border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-sm font-black text-[#B5532E]"
                  />
                </div>
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Compare-at Price (₦)</label>
                  <input
                    type="number"
                    min="0"
                    value={oldPriceNgn}
                    onChange={(e) => setOldPriceNgn(e.target.value)}
                    placeholder="55000"
                    className="w-full px-3.5 py-2.5 rounded-xl bg-white border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Stock Units *</label>
                  <input
                    type="number"
                    min="0"
                    required
                    value={stockLeft}
                    onChange={(e) => setStockLeft(e.target.value)}
                    className="w-full px-3.5 py-2.5 rounded-xl bg-white border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-sm font-bold"
                  />
                </div>
              </div>
            </div>

            {/* Section 3: Multi-Image Gallery & Featured Thumbnail */}
            <div className="p-4 sm:p-5 rounded-2xl bg-[#FAF7F2] border border-[#E7D5BC]/80 space-y-3">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="text-xs font-black uppercase tracking-wider text-[#1D1917]">
                  3. Product Photos &amp; Featured Thumbnail
                </span>
                <label className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-[#B5532E] hover:bg-[#9E4524] text-white text-xs font-bold cursor-pointer">
                  <i className={`fas ${uploadingImage ? 'fa-spinner fa-spin' : 'fa-cloud-arrow-up'}`}></i>
                  <span>{uploadingImage ? 'Uploading...' : 'Upload Images'}</span>
                  <input
                    type="file"
                    multiple
                    accept=".jpg,.jpeg,.png,.webp,.gif"
                    onChange={handleMultiImageUpload}
                    disabled={uploadingImage}
                    className="hidden"
                  />
                </label>
              </div>

              <div className="flex gap-2">
                <input
                  type="text"
                  value={imageUrlInput}
                  onChange={(e) => setImageUrlInput(e.target.value)}
                  placeholder="Or paste external image URL (https://...)"
                  className="flex-1 px-3 py-2 rounded-xl bg-white border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-xs"
                />
                <button
                  type="button"
                  onClick={addImageUrl}
                  className="px-3.5 py-2 rounded-xl bg-white border border-[#E7D5BC] text-xs font-bold text-[#1D1917] hover:border-[#B5532E] cursor-pointer"
                >
                  Add URL
                </button>
              </div>

              {gallery.length > 0 && (
                <div className="grid grid-cols-3 sm:grid-cols-5 gap-2.5 pt-1">
                  {gallery.map((url) => {
                    const isFeatured = featuredImage === url;
                    return (
                      <div
                        key={url}
                        className={`relative rounded-xl overflow-hidden border-2 bg-white ${
                          isFeatured ? 'border-[#B5532E]' : 'border-[#E7D5BC]'
                        }`}
                      >
                        <img src={url} alt="Preview" className="w-full h-20 object-cover" />
                        <div className="p-1 flex items-center justify-between gap-1 bg-white text-[10px]">
                          <button
                            type="button"
                            onClick={() => setFeaturedImage(url)}
                            className={`font-bold border-0 bg-transparent cursor-pointer ${
                              isFeatured ? 'text-[#B5532E]' : 'text-[#78716C]'
                            }`}
                          >
                            {isFeatured ? '★ Main' : 'Set Main'}
                          </button>
                          <button
                            type="button"
                            onClick={() => removeGalleryImage(url)}
                            className="text-rose-600 font-bold border-0 bg-transparent cursor-pointer"
                            aria-label="Remove image"
                          >
                            ×
                          </button>
                        </div>
                      </div>
                    );
                  })}
                </div>
              )}
            </div>

            {/* Section 4: Variants & Pre-Order */}
            <div className="p-4 sm:p-5 rounded-2xl bg-[#FAF7F2] border border-[#E7D5BC]/80 space-y-3">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <label className="inline-flex items-center gap-2 text-xs font-black text-[#1D1917] cursor-pointer">
                  <input
                    type="checkbox"
                    checked={hasVariants}
                    onChange={(e) => setHasVariants(e.target.checked)}
                    className="w-4 h-4 accent-[#B5532E]"
                  />
                  <span>4. Configure Product Variants (Colors, Sizes, Specs)</span>
                </label>

                <label className="inline-flex items-center gap-2 text-xs font-bold text-[#1D1917] cursor-pointer">
                  <input
                    type="checkbox"
                    checked={isPreorder}
                    onChange={(e) => setIsPreorder(e.target.checked)}
                    className="w-4 h-4 accent-[#B5532E]"
                  />
                  <span>Mark as Pre-Order Item</span>
                </label>
              </div>

              {hasVariants && (
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-1">
                  <input
                    type="text"
                    value={variantColors}
                    onChange={(e) => setVariantColors(e.target.value)}
                    placeholder="Colors: Black, Silver"
                    className="px-3 py-2 rounded-xl bg-white border border-[#E7D5BC] text-xs"
                  />
                  <input
                    type="text"
                    value={variantSizes}
                    onChange={(e) => setVariantSizes(e.target.value)}
                    placeholder="Sizes: M, L, XL"
                    className="px-3 py-2 rounded-xl bg-white border border-[#E7D5BC] text-xs"
                  />
                  <input
                    type="text"
                    value={variantSpecs}
                    onChange={(e) => setVariantSpecs(e.target.value)}
                    placeholder="Specs: 128GB, 256GB"
                    className="px-3 py-2 rounded-xl bg-white border border-[#E7D5BC] text-xs"
                  />
                </div>
              )}

              {isPreorder && (
                <input
                  type="text"
                  value={preorderNote}
                  onChange={(e) => setPreorderNote(e.target.value)}
                  placeholder="Pre-order dispatch timeline (e.g., Ships in 5 days)"
                  className="w-full px-3 py-2 rounded-xl bg-white border border-[#E7D5BC] text-xs"
                />
              )}
            </div>

            {/* Section 5: Description, Key Highlights, Specs & What's In The Box */}
            <div className="p-4 sm:p-5 rounded-2xl bg-[#FAF7F2] border border-[#E7D5BC]/80 space-y-4">
              <span className="text-xs font-black uppercase tracking-wider text-[#1D1917] block">
                5. Description, Highlights &amp; Specifications
              </span>

              <div>
                <label className="block text-xs font-bold text-[#1D1917] mb-1">Product Description</label>
                <textarea
                  rows={3}
                  value={description}
                  onChange={(e) => setDescription(e.target.value)}
                  placeholder="Full overview of the product, warranty coverage, and authentic origin..."
                  className="w-full px-3.5 py-2.5 rounded-xl bg-white border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-sm resize-none"
                />
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Key Highlights (1 per line)</label>
                  <textarea
                    rows={3}
                    value={highlightsText}
                    onChange={(e) => setHighlightsText(e.target.value)}
                    placeholder={'Active Noise Cancellation\n30-Hour Battery Life\n1 Year Manufacturer Warranty'}
                    className="w-full px-3 py-2 rounded-xl bg-white border border-[#E7D5BC] text-xs resize-none"
                  />
                </div>
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">What&apos;s In The Box (1 per line)</label>
                  <textarea
                    rows={3}
                    value={boxContentsText}
                    onChange={(e) => setBoxContentsText(e.target.value)}
                    placeholder={'1x Main Device\n1x USB-C Charging Cable\nUser Manual & Warranty Card'}
                    className="w-full px-3 py-2 rounded-xl bg-white border border-[#E7D5BC] text-xs resize-none"
                  />
                </div>
              </div>

              <div>
                <div className="flex items-center justify-between mb-1.5">
                  <label className="text-xs font-bold text-[#1D1917]">Technical Specifications</label>
                  <button
                    type="button"
                    onClick={() => setSpecs((prev) => [...prev, { label: '', value: '' }])}
                    className="text-[11px] font-bold text-[#B5532E] border-0 bg-transparent cursor-pointer hover:underline"
                  >
                    + Add Spec Row
                  </button>
                </div>
                <div className="space-y-2">
                  {specs.map((spec, idx) => (
                    <div key={idx} className="grid grid-cols-5 gap-2">
                      <input
                        type="text"
                        value={spec.label}
                        onChange={(e) => {
                          const val = e.target.value;
                          setSpecs((prev) => prev.map((row, i) => (i === idx ? { ...row, label: val } : row)));
                        }}
                        placeholder="Attribute (e.g. Battery)"
                        className="col-span-2 px-3 py-1.5 rounded-lg bg-white border border-[#E7D5BC] text-xs"
                      />
                      <input
                        type="text"
                        value={spec.value}
                        onChange={(e) => {
                          const val = e.target.value;
                          setSpecs((prev) => prev.map((row, i) => (i === idx ? { ...row, value: val } : row)));
                        }}
                        placeholder="Value (e.g. 5000mAh)"
                        className="col-span-3 px-3 py-1.5 rounded-lg bg-white border border-[#E7D5BC] text-xs"
                      />
                    </div>
                  ))}
                </div>
              </div>
            </div>

            <button
              type="submit"
              disabled={submitting || uploadingImage}
              className="w-full py-3.5 rounded-xl bg-[#B5532E] hover:bg-[#9E4524] disabled:opacity-60 text-white font-black text-sm shadow-sm transition cursor-pointer flex items-center justify-center gap-2 border-0 apple-pressable"
            >
              {submitting ? (
                <>
                  <i className="fas fa-circle-notch fa-spin"></i>
                  <span>{isEditing ? 'Saving Changes...' : 'Publishing Product...'}</span>
                </>
              ) : (
                <>
                  <i className="fas fa-check-circle"></i>
                  <span>{isEditing ? 'Save Product Changes' : 'Publish Product Now'}</span>
                </>
              )}
            </button>
          </form>
        </div>
      </div>

      {/* Right Column: Real-Time Storefront Preview Card + Optional Recent Listings */}
      <div className="lg:col-span-4 space-y-5">
        <div className="bg-white rounded-3xl border border-[#E7D5BC] shadow-xs p-5">
          <div className="text-[11px] font-black uppercase tracking-wider text-[#78716C] mb-3 flex items-center gap-1.5">
            <i className="fas fa-eye text-[#B5532E]"></i>
            <span>Live Storefront Preview</span>
          </div>
          <div className="rounded-2xl border border-[#E7D5BC] overflow-hidden bg-[#FAF7F2]">
            <div className="relative h-44 bg-white">
              <img src={previewImg} alt={title || 'Product preview'} className="w-full h-full object-cover" />
              {discountPct > 0 && (
                <span className="absolute top-2.5 left-2.5 px-2 py-0.5 rounded-full bg-[#B5532E] text-white text-[10px] font-black">
                  -{discountPct}%
                </span>
              )}
              {isPreorder && (
                <span className="absolute top-2.5 right-2.5 px-2 py-0.5 rounded-full bg-amber-400 text-gray-950 text-[10px] font-black">
                  Pre-Order
                </span>
              )}
            </div>
            <div className="p-4 space-y-1.5">
              <div className="text-[10px] font-bold uppercase text-[#B5532E]">
                {brand.trim() || 'Brand'} &bull; {CATEGORIES.find((c) => c.slug === category)?.label || category}
              </div>
              <div className="text-sm font-bold text-[#1D1917] line-clamp-2">
                {title.trim() || 'Your Product Title Appears Here'}
              </div>
              <div className="flex items-baseline gap-2 pt-1">
                <span className="text-base font-black text-[#1D1917]">
                  ₦{Number(priceNgn || 0).toLocaleString()}
                </span>
                {Number(oldPriceNgn) > Number(priceNgn || 0) && (
                  <span className="text-xs text-[#78716C] line-through">
                    ₦{Number(oldPriceNgn).toLocaleString()}
                  </span>
                )}
              </div>
              <div className="text-[11px] text-[#78716C] pt-1">
                {Number(stockLeft || 0)} units in stock &bull; {productType === 'digital' ? 'Instant Digital' : 'Manga Express'}
              </div>
            </div>
          </div>
        </div>

        {showListingsSidebar && (
          <div className="bg-white rounded-3xl border border-[#E7D5BC] shadow-xs p-5">
            <div className="flex items-center justify-between mb-3 pb-2.5 border-b border-[#E7D5BC]/70">
              <div>
                <h4 className="text-sm font-black text-[#1D1917]">Live Storefront Catalog</h4>
                <p className="text-[11px] text-[#78716C]">{recentProducts.length} active products in MySQL</p>
              </div>
              <button
                type="button"
                onClick={loadProducts}
                className="px-2.5 py-1 rounded-lg bg-[#FAF7F2] border border-[#E7D5BC] text-[11px] font-bold text-[#1D1917] cursor-pointer"
              >
                <i className={`fas fa-arrows-rotate mr-1 ${loadingProducts ? 'fa-spin' : ''}`}></i>
                Refresh
              </button>
            </div>
            {recentProducts.length === 0 ? (
              <p className="text-xs text-[#78716C] py-6 text-center">No products listed yet.</p>
            ) : (
              <div className="space-y-2.5 max-h-[340px] overflow-y-auto pr-1">
                {recentProducts.map((p) => (
                  <Link
                    key={p.id}
                    href={`/product/${p.id}`}
                    className="flex items-center gap-3 p-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC]/80 hover:border-[#B5532E] transition no-underline"
                  >
                    <img src={p.image} alt={p.title} className="w-12 h-12 rounded-lg object-cover bg-white shrink-0" />
                    <div className="min-w-0 flex-1">
                      <div className="text-xs font-bold text-[#1D1917] truncate">{p.title}</div>
                      <div className="text-[11px] text-[#78716C] truncate">
                        ₦{Number(p.priceNgn).toLocaleString()} &bull; {p.stockLeft} left
                      </div>
                    </div>
                  </Link>
                ))}
              </div>
            )}
          </div>
        )}
      </div>
    </div>
  );
}
