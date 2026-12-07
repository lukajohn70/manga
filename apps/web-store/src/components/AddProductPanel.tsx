'use client';

import * as React from 'react';
import { useState, useEffect } from 'react';
import Link from 'next/link';
import { toast } from 'sonner';
import { useStore } from '../context/StoreContext';

interface PublishedProduct {
  id: string;
  title: string;
  brand: string;
  category: string;
  categoryName: string;
  priceNgn: number;
  oldPriceNgn?: number;
  image: string;
  storeName: string;
  stockLeft: number;
}

interface AddProductPanelProps {
  id?: string;
  onProductCreated?: (product: PublishedProduct) => void;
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

export function AddProductPanel({ id = 'add-product', onProductCreated }: AddProductPanelProps) {
  const { user } = useStore();

  const [title, setTitle] = useState('');
  const [category, setCategory] = useState('computing');
  const [brand, setBrand] = useState('');
  const [priceNgn, setPriceNgn] = useState('');
  const [oldPriceNgn, setOldPriceNgn] = useState('');
  const [stockLeft, setStockLeft] = useState('25');
  const [imageUrl, setImageUrl] = useState('');
  const [description, setDescription] = useState('');

  const [uploadingImage, setUploadingImage] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [recentProducts, setRecentProducts] = useState<PublishedProduct[]>([]);
  const [loadingProducts, setLoadingProducts] = useState(false);

  const loadProducts = async () => {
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
  }, []);

  const authHeaders = (): Record<string, string> => {
    const headers: Record<string, string> = {};
    const csrf = getCsrfTokenFromCookie();
    if (csrf) headers['x-csrf-token'] = csrf;
    if (user?.token) headers['Authorization'] = `Bearer ${user.token}`;
    return headers;
  };

  const handleImageUpload = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;

    setUploadingImage(true);
    setError(null);
    try {
      const formData = new FormData();
      formData.append('file', file);

      const res = await fetch('/api/upload', {
        method: 'POST',
        headers: authHeaders(),
        body: formData,
      });
      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Image upload failed.');
      }
      setImageUrl(data.url || '');
      toast.success('Product image uploaded and verified.');
    } catch (err: any) {
      const msg = err.message || 'Unable to upload image.';
      setError(msg);
      toast.error(msg);
    } finally {
      setUploadingImage(false);
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setSubmitting(true);

    try {
      const res = await fetch('/api/products', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          ...authHeaders(),
        },
        body: JSON.stringify({
          title,
          category,
          brand: brand.trim() || 'Generic',
          priceNgn: Number(priceNgn),
          oldPriceNgn: oldPriceNgn ? Number(oldPriceNgn) : null,
          stockLeft: Number(stockLeft || 25),
          imageUrl: imageUrl.trim(),
          description: description.trim(),
        }),
      });

      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Failed to publish product.');
      }

      toast.success(data.message || 'Product published to the marketplace!');
      setTitle('');
      setBrand('');
      setPriceNgn('');
      setOldPriceNgn('');
      setStockLeft('25');
      setImageUrl('');
      setDescription('');

      if (data.product) {
        setRecentProducts((prev) => [data.product, ...prev]);
        onProductCreated?.(data.product);
      } else {
        loadProducts();
      }
    } catch (err: any) {
      const msg = err.message || 'Failed to create product.';
      setError(msg);
      toast.error(msg);
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div id={id} className="mt-8 grid grid-cols-1 lg:grid-cols-12 gap-6">
      <div className="lg:col-span-7 bg-white rounded-2xl border border-[#E7D5BC] shadow-xs p-6">
        <div className="flex items-center justify-between gap-3 mb-5 pb-4 border-b border-[#E7D5BC]/70">
          <div>
            <h3 className="text-base font-black text-[#1D1917] flex items-center gap-2">
              <i className="fas fa-plus-circle text-[#B5532E]"></i>
              <span>Add New Product to Marketplace</span>
            </h3>
            <p className="text-xs text-[#78716C] mt-0.5">
              Published items appear immediately on the storefront, search, and shop catalog.
            </p>
          </div>
          <Link
            href="/shop"
            className="text-xs font-bold text-[#B5532E] hover:underline whitespace-nowrap"
          >
            View Shop &rarr;
          </Link>
        </div>

        {error && (
          <div className="mb-4 p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs font-medium flex items-center gap-2">
            <i className="fas fa-circle-exclamation shrink-0"></i>
            <span>{error}</span>
          </div>
        )}

        <form onSubmit={handleSubmit} className="space-y-4">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div className="sm:col-span-2">
              <label className="block text-xs font-bold text-[#1D1917] mb-1">Product Title *</label>
              <input
                type="text"
                required
                value={title}
                onChange={(e) => setTitle(e.target.value)}
                placeholder="e.g., Apple AirPods Pro (2nd Gen) USB-C"
                className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-sm"
              />
            </div>

            <div>
              <label className="block text-xs font-bold text-[#1D1917] mb-1">Category *</label>
              <select
                value={category}
                onChange={(e) => setCategory(e.target.value)}
                className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-sm"
              >
                {CATEGORIES.map((c) => (
                  <option key={c.slug} value={c.slug}>
                    {c.label}
                  </option>
                ))}
              </select>
            </div>

            <div>
              <label className="block text-xs font-bold text-[#1D1917] mb-1">Brand</label>
              <input
                type="text"
                value={brand}
                onChange={(e) => setBrand(e.target.value)}
                placeholder="e.g., Apple, Samsung, Oraimo"
                className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-sm"
              />
            </div>

            <div>
              <label className="block text-xs font-bold text-[#1D1917] mb-1">Selling Price (₦) *</label>
              <input
                type="number"
                min="1"
                required
                value={priceNgn}
                onChange={(e) => setPriceNgn(e.target.value)}
                placeholder="e.g., 45000"
                className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-sm"
              />
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="block text-xs font-bold text-[#1D1917] mb-1">Old Price (₦)</label>
                <input
                  type="number"
                  min="0"
                  value={oldPriceNgn}
                  onChange={(e) => setOldPriceNgn(e.target.value)}
                  placeholder="Optional"
                  className="w-full px-3 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-sm"
                />
              </div>
              <div>
                <label className="block text-xs font-bold text-[#1D1917] mb-1">Stock Qty</label>
                <input
                  type="number"
                  min="0"
                  value={stockLeft}
                  onChange={(e) => setStockLeft(e.target.value)}
                  className="w-full px-3 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-sm"
                />
              </div>
            </div>
          </div>

          <div className="p-3.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] space-y-2.5">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <label className="text-xs font-bold text-[#1D1917]">Product Image (Upload or URL)</label>
              <label className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-white border border-[#E7D5BC] text-xs font-bold text-[#B5532E] cursor-pointer hover:bg-[#FAF7F2]">
                <i className="fas fa-upload text-[11px]"></i>
                <span>{uploadingImage ? 'Uploading...' : 'Upload Image'}</span>
                <input
                  type="file"
                  accept=".jpg,.jpeg,.png,.webp,.gif"
                  onChange={handleImageUpload}
                  disabled={uploadingImage}
                  className="hidden"
                />
              </label>
            </div>
            <input
              type="text"
              value={imageUrl}
              onChange={(e) => setImageUrl(e.target.value)}
              placeholder="/uploads/... or https://images.unsplash.com/..."
              className="w-full px-3 py-2 rounded-lg bg-white border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-xs"
            />
          </div>

          <div>
            <label className="block text-xs font-bold text-[#1D1917] mb-1">Product Description</label>
            <textarea
              rows={3}
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              placeholder="Key features, condition, warranty, and what is included in the box..."
              className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] focus:border-[#B5532E] focus:outline-none text-sm resize-none"
            />
          </div>

          <button
            type="submit"
            disabled={submitting || uploadingImage}
            className="w-full py-3 rounded-xl bg-[#B5532E] hover:bg-[#9E4524] disabled:opacity-60 text-white font-black text-sm shadow-sm transition cursor-pointer flex items-center justify-center gap-2 border-0 apple-pressable"
          >
            {submitting ? (
              <>
                <i className="fas fa-circle-notch fa-spin"></i>
                <span>Publishing Product...</span>
              </>
            ) : (
              <>
                <i className="fas fa-check-circle"></i>
                <span>Publish Product Now</span>
              </>
            )}
          </button>
        </form>
      </div>

      <div className="lg:col-span-5 bg-white rounded-2xl border border-[#E7D5BC] shadow-xs p-6 flex flex-col">
        <div className="flex items-center justify-between mb-4 pb-3 border-b border-[#E7D5BC]/70">
          <div>
            <h4 className="text-sm font-black text-[#1D1917]">Live Storefront Listings</h4>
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
          <div className="flex-1 flex flex-col items-center justify-center text-center py-10 text-xs text-[#78716C]">
            <i className="fas fa-box-open text-3xl text-[#E7D5BC] mb-2"></i>
            <p className="font-semibold text-[#1D1917]">No products listed yet</p>
            <p className="mt-1 max-w-xs">Use the form on the left to publish your first product to Manga.</p>
          </div>
        ) : (
          <div className="space-y-3 max-h-[520px] overflow-y-auto pr-1">
            {recentProducts.map((p) => (
              <Link
                key={p.id}
                href={`/product/${p.id}`}
                className="flex items-center gap-3 p-3 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC]/80 hover:border-[#B5532E] transition no-underline"
              >
                <img
                  src={p.image}
                  alt={p.title}
                  className="w-14 h-14 rounded-lg object-cover bg-white border border-[#E7D5BC] shrink-0"
                />
                <div className="min-w-0 flex-1">
                  <div className="text-xs font-bold text-[#1D1917] truncate">{p.title}</div>
                  <div className="text-[11px] text-[#78716C] truncate">
                    {p.categoryName} &bull; {p.storeName} &bull; {p.stockLeft} in stock
                  </div>
                  <div className="text-xs font-black text-[#B5532E] mt-0.5">
                    ₦{Number(p.priceNgn).toLocaleString()}
                  </div>
                </div>
              </Link>
            ))}
          </div>
        )}
      </div>
    </div>
  );
}
