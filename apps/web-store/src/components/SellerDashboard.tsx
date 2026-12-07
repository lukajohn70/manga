'use client';

import * as React from 'react';
import { useState, useEffect, useCallback } from 'react';
import Link from 'next/link';
import { toast } from 'sonner';
import { useStore } from '../context/StoreContext';
import { AddProductPanel, ProductRecord } from './AddProductPanel';

interface VendorProfile {
  id: string;
  businessName: string;
  ownerName: string;
  email: string;
  phone: string;
  supportEmail: string;
  city: string;
  description: string;
  bankName: string;
  accountNumber: string;
  accountName: string;
  tier: string;
  status: string;
  rating: number;
}

interface DashboardKpis {
  availableBalanceNgn: number;
  grossSalesNgn: number;
  activeProductsCount: number;
  openOrdersCount: number;
}

interface VendorOrder {
  orderNumber: string;
  status: string;
  shipmentStatus: string;
  buyerName: string;
  buyerCity: string;
  totalNgn: number;
  placedAt: string;
  items: Array<{ title: string; qty: number; priceNgn: number; image?: string }>;
}

interface VendorPayout {
  id: string;
  amountNgn: number;
  currency: string;
  bankName: string;
  accountNumber: string;
  accountName: string;
  status: string;
  reference: string;
  createdAt: string;
}

const NIGERIAN_BANKS = [
  'Access Bank',
  'Guaranty Trust Bank (GTBank)',
  'Zenith Bank',
  'First Bank of Nigeria',
  'United Bank for Africa (UBA)',
  'Kuda Microfinance Bank',
  'OPay (PayCom)',
  'PalmPay',
  'Moniepoint MFB',
  'Stanbic IBTC Bank',
  'Fidelity Bank',
  'First City Monument Bank (FCMB)',
  'Sterling Bank',
  'Wema Bank (ALAT)',
  'Union Bank of Nigeria',
  'Polaris Bank',
  'Keystone Bank',
  'Taj Bank',
];

function getCsrfTokenFromCookie(): string | undefined {
  if (typeof document === 'undefined') return undefined;
  const match = document.cookie.match(/(?:^|;\s*)manga_csrf=([^;]+)/);
  return match ? decodeURIComponent(match[1]) : undefined;
}

export function SellerDashboard() {
  const { user, logoutCustomer } = useStore();

  const [activeTab, setActiveTab] = useState<'products' | 'settings' | 'orders' | 'payouts'>('products');
  const [showProductForm, setShowProductForm] = useState(false);
  const [editingProduct, setEditingProduct] = useState<ProductRecord | null>(null);

  const [loading, setLoading] = useState(true);
  const [vendor, setVendor] = useState<VendorProfile | null>(null);
  const [kpis, setKpis] = useState<DashboardKpis>({
    availableBalanceNgn: 0,
    grossSalesNgn: 0,
    activeProductsCount: 0,
    openOrdersCount: 0,
  });
  const [products, setProducts] = useState<ProductRecord[]>([]);
  const [orders, setOrders] = useState<VendorOrder[]>([]);
  const [payouts, setPayouts] = useState<VendorPayout[]>([]);
  const [stockDrafts, setStockDrafts] = useState<Record<string, string>>({});

  // Store Profile & Bank Payout State
  const [storeName, setStoreName] = useState('');
  const [ownerName, setOwnerName] = useState('');
  const [phone, setPhone] = useState('');
  const [supportEmail, setSupportEmail] = useState('');
  const [city, setCity] = useState('Kaduna');
  const [description, setDescription] = useState('');
  const [bankName, setBankName] = useState('Access Bank');
  const [accountNumber, setAccountNumber] = useState('');
  const [accountName, setAccountName] = useState('');
  const [savingProfile, setSavingProfile] = useState(false);

  // Payout Withdrawal Modal
  const [showPayoutModal, setShowPayoutModal] = useState(false);
  const [withdrawAmount, setWithdrawAmount] = useState('');
  const [requestingPayout, setRequestingPayout] = useState(false);

  const authHeaders = useCallback((): Record<string, string> => {
    const h: Record<string, string> = {};
    const csrf = getCsrfTokenFromCookie();
    if (csrf) h['x-csrf-token'] = csrf;
    if (user?.token) h['Authorization'] = `Bearer ${user.token}`;
    return h;
  }, [user?.token]);

  const loadDashboard = useCallback(async () => {
    setLoading(true);
    try {
      const res = await fetch('/api/vendor/dashboard', { headers: authHeaders() });
      const data = await res.json();
      if (data?.success) {
        setVendor(data.vendor);
        setKpis(data.kpis);
        setProducts(data.products || []);
        setOrders(data.orders || []);
        setPayouts(data.payouts || []);

        const drafts: Record<string, string> = {};
        for (const p of data.products || []) {
          drafts[p.id] = String(p.stockLeft ?? 25);
        }
        setStockDrafts(drafts);

        if (data.vendor) {
          setStoreName(data.vendor.businessName || '');
          setOwnerName(data.vendor.ownerName || '');
          setPhone(data.vendor.phone || '');
          setSupportEmail(data.vendor.supportEmail || '');
          setCity(data.vendor.city || 'Kaduna');
          setDescription(data.vendor.description || '');
          setBankName(data.vendor.bankName || 'Access Bank');
          setAccountNumber(data.vendor.accountNumber || '');
          setAccountName(data.vendor.accountName || '');
        }
      }
    } catch {
      toast.error('Unable to load Seller Central dashboard.');
    } finally {
      setLoading(false);
    }
  }, [authHeaders]);

  useEffect(() => {
    loadDashboard();
  }, [loadDashboard]);

  const handleStockUpdate = async (productId: string) => {
    const nextStock = Number(stockDrafts[productId] ?? 0);
    if (Number.isNaN(nextStock) || nextStock < 0) return;

    try {
      const res = await fetch(`/api/products/${productId}`, {
        method: 'PATCH',
        headers: { 'Content-Type': 'application/json', ...authHeaders() },
        body: JSON.stringify({ stockLeft: nextStock }),
      });
      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Stock update failed.');
      }
      toast.success('Stock level updated.');
      setProducts((prev) => prev.map((p) => (p.id === productId ? { ...p, stockLeft: nextStock } : p)));
    } catch (err: any) {
      toast.error(err.message || 'Unable to adjust stock.');
    }
  };

  const handleDeleteProduct = async (productId: string, title: string) => {
    if (typeof window !== 'undefined' && !window.confirm(`Remove "${title}" from your store catalog?`)) {
      return;
    }
    try {
      const res = await fetch(`/api/products/${productId}`, {
        method: 'DELETE',
        headers: authHeaders(),
      });
      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Failed to delete product.');
      }
      toast.success('Product removed from catalog.');
      loadDashboard();
    } catch (err: any) {
      toast.error(err.message || 'Failed to delete product.');
    }
  };

  const handleOrderStatusChange = async (orderNumber: string, status: string) => {
    try {
      const res = await fetch(`/api/vendor/orders/${encodeURIComponent(orderNumber)}`, {
        method: 'PATCH',
        headers: { 'Content-Type': 'application/json', ...authHeaders() },
        body: JSON.stringify({ status }),
      });
      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Failed to update order status.');
      }
      toast.success(data.message || 'Order status updated.');
      loadDashboard();
    } catch (err: any) {
      toast.error(err.message || 'Unable to update order.');
    }
  };

  const handleSaveProfile = async (e: React.FormEvent) => {
    e.preventDefault();
    setSavingProfile(true);
    try {
      const res = await fetch('/api/vendor/profile', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', ...authHeaders() },
        body: JSON.stringify({
          businessName: storeName,
          ownerName,
          phone,
          supportEmail,
          city,
          description,
          bankName,
          accountNumber,
          accountName,
        }),
      });
      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Failed to update store settings.');
      }
      toast.success(data.message || 'Store profile and payout details updated!');
      loadDashboard();
    } catch (err: any) {
      toast.error(err.message || 'Failed to save settings.');
    } finally {
      setSavingProfile(false);
    }
  };

  const handleRequestPayout = async (e: React.FormEvent) => {
    e.preventDefault();
    setRequestingPayout(true);
    try {
      const res = await fetch('/api/vendor/payouts', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', ...authHeaders() },
        body: JSON.stringify({ amountNgn: Number(withdrawAmount) }),
      });
      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Withdrawal request failed.');
      }
      toast.success(data.message || 'Payout withdrawal requested!');
      setShowPayoutModal(false);
      setWithdrawAmount('');
      loadDashboard();
    } catch (err: any) {
      toast.error(err.message || 'Failed to submit withdrawal.');
    } finally {
      setRequestingPayout(false);
    }
  };

  const openCreateForm = () => {
    setEditingProduct(null);
    setActiveTab('products');
    setShowProductForm(true);
  };

  return (
    <section id="merchant-console" className="py-10 bg-[#FAF7F2] border-b border-[#E7D5BC]/60">
      <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        {/* Store Identity & Quick Actions Bar */}
        <div className="p-6 sm:p-7 rounded-3xl bg-white border border-[#E7D5BC] shadow-xs mb-6 flex flex-col lg:flex-row items-start lg:items-center justify-between gap-5">
          <div className="flex items-center gap-4">
            <div className="w-14 h-14 rounded-2xl bg-[#B5532E] text-white flex items-center justify-center text-2xl font-black shadow-sm shrink-0">
              <i className="fas fa-store"></i>
            </div>
            <div>
              <div className="flex flex-wrap items-center gap-2 mb-1">
                <h1 className="text-xl sm:text-2xl font-black text-[#1D1917] tracking-tight">
                  {vendor?.businessName || `${user?.name} Storefront`}
                </h1>
                <span className="px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[11px] font-bold border border-emerald-300 flex items-center gap-1">
                  <i className="fas fa-certificate text-emerald-600"></i> Verified Seller Central
                </span>
              </div>
              <p className="text-xs text-[#78716C] flex flex-wrap items-center gap-3">
                <span><i className="far fa-envelope mr-1 text-[#B5532E]"></i>{vendor?.email || user?.email}</span>
                <span>•</span>
                <span><i className="fas fa-location-dot mr-1 text-[#4F6B3A]"></i>{vendor?.city || 'Kaduna'} Hub</span>
              </p>
            </div>
          </div>

          <div className="flex flex-wrap items-center gap-2.5">
            <button
              type="button"
              onClick={openCreateForm}
              className="px-4 py-2.5 rounded-xl bg-[#B5532E] hover:bg-[#9E4524] text-white text-xs font-black transition flex items-center gap-1.5 cursor-pointer border-0 apple-pressable"
            >
              <i className="fas fa-plus"></i>
              <span>Add New Product</span>
            </button>
            <button
              type="button"
              onClick={() => setShowPayoutModal(true)}
              className="px-4 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition flex items-center gap-1.5 cursor-pointer border-0 apple-pressable"
            >
              <i className="fas fa-money-bill-transfer"></i>
              <span>Withdraw</span>
            </button>
            <button
              type="button"
              onClick={() => logoutCustomer()}
              className="px-4 py-2.5 rounded-xl bg-rose-50 border border-rose-200 text-[#B3261E] text-xs font-semibold transition cursor-pointer hover:bg-rose-100 apple-pressable"
            >
              <i className="fas fa-arrow-right-from-bracket mr-1"></i> Sign Out
            </button>
          </div>
        </div>

        {/* 4-Card KPI Strip (Zavora Style without AI Card) */}
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
          <div className="bg-white p-5 rounded-3xl border border-[#E7D5BC] shadow-xs flex flex-col justify-between">
            <div>
              <span className="text-[11px] font-bold text-[#78716C] uppercase tracking-wider">Available Balance</span>
              <p className="text-2xl font-black text-emerald-700 mt-1.5">
                ₦{Number(kpis.availableBalanceNgn || 0).toLocaleString()}
              </p>
            </div>
            <button
              type="button"
              onClick={() => setShowPayoutModal(true)}
              className="mt-3 w-full py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold rounded-xl transition cursor-pointer border-0"
            >
              Withdraw to Bank
            </button>
          </div>

          <div className="bg-white p-5 rounded-3xl border border-[#E7D5BC] shadow-xs">
            <span className="text-[11px] font-bold text-[#78716C] uppercase tracking-wider">Gross Sales</span>
            <p className="text-2xl font-black text-[#1D1917] mt-1.5">
              ₦{Number(kpis.grossSalesNgn || 0).toLocaleString()}
            </p>
            <p className="text-[11px] text-[#78716C] mt-1">Across all store orders</p>
          </div>

          <div className="bg-white p-5 rounded-3xl border border-[#E7D5BC] shadow-xs">
            <span className="text-[11px] font-bold text-[#78716C] uppercase tracking-wider">Active Products</span>
            <p className="text-2xl font-black text-[#B5532E] mt-1.5">{kpis.activeProductsCount}</p>
            <p className="text-[11px] text-[#78716C] mt-1">Listed in your catalog</p>
          </div>

          <div className="bg-white p-5 rounded-3xl border border-[#E7D5BC] shadow-xs">
            <span className="text-[11px] font-bold text-[#78716C] uppercase tracking-wider">Open Orders</span>
            <p className="text-2xl font-black text-[#1D1917] mt-1.5">{kpis.openOrdersCount}</p>
            <p className="text-[11px] text-[#78716C] mt-1">Pending courier fulfillment</p>
          </div>
        </div>

        {/* Inline Product Creator / Editor when toggled */}
        {(showProductForm || editingProduct) && (
          <div className="mb-8">
            <AddProductPanel
              id="add-product"
              editingProduct={editingProduct}
              showListingsSidebar={false}
              onCancelEdit={() => {
                setEditingProduct(null);
                setShowProductForm(false);
              }}
              onProductCreated={() => {
                setShowProductForm(false);
                loadDashboard();
              }}
              onProductUpdated={() => {
                setEditingProduct(null);
                setShowProductForm(false);
                loadDashboard();
              }}
            />
          </div>
        )}

        {/* Main Tabbed Seller Hub (No AI Tabs) */}
        <div className="bg-white rounded-3xl border border-[#E7D5BC] shadow-xs overflow-hidden">
          <div className="border-b border-[#E7D5BC] px-4 sm:px-6 pt-4 flex gap-4 sm:gap-6 overflow-x-auto whitespace-nowrap">
            <button
              type="button"
              onClick={() => setActiveTab('products')}
              className={`pb-4 font-bold text-sm border-b-2 flex items-center gap-2 bg-transparent border-t-0 border-l-0 border-r-0 cursor-pointer ${
                activeTab === 'products'
                  ? 'border-[#B5532E] text-[#B5532E]'
                  : 'border-transparent text-[#78716C] hover:text-[#1D1917]'
              }`}
            >
              <i className="fas fa-box"></i>
              <span>My Products &amp; Inventory</span>
              <span className="px-2 py-0.5 rounded-full bg-[#FAF7F2] border border-[#E7D5BC] text-[11px] font-black text-[#B5532E]">
                {products.length}
              </span>
            </button>

            <button
              type="button"
              onClick={() => setActiveTab('orders')}
              className={`pb-4 font-bold text-sm border-b-2 flex items-center gap-2 bg-transparent border-t-0 border-l-0 border-r-0 cursor-pointer ${
                activeTab === 'orders'
                  ? 'border-[#B5532E] text-[#B5532E]'
                  : 'border-transparent text-[#78716C] hover:text-[#1D1917]'
              }`}
            >
              <i className="fas fa-truck-fast"></i>
              <span>Fulfillment &amp; Orders</span>
              <span className="px-2 py-0.5 rounded-full bg-[#FAF7F2] border border-[#E7D5BC] text-[11px] font-bold">
                {orders.length}
              </span>
            </button>

            <button
              type="button"
              onClick={() => setActiveTab('settings')}
              className={`pb-4 font-bold text-sm border-b-2 flex items-center gap-2 bg-transparent border-t-0 border-l-0 border-r-0 cursor-pointer ${
                activeTab === 'settings'
                  ? 'border-[#B5532E] text-[#B5532E]'
                  : 'border-transparent text-[#78716C] hover:text-[#1D1917]'
              }`}
            >
              <i className="fas fa-store"></i>
              <span>Store &amp; Payout Accounts</span>
            </button>

            <button
              type="button"
              onClick={() => setActiveTab('payouts')}
              className={`pb-4 font-bold text-sm border-b-2 flex items-center gap-2 bg-transparent border-t-0 border-l-0 border-r-0 cursor-pointer ${
                activeTab === 'payouts'
                  ? 'border-[#B5532E] text-[#B5532E]'
                  : 'border-transparent text-[#78716C] hover:text-[#1D1917]'
              }`}
            >
              <i className="fas fa-building-columns"></i>
              <span>Settlements &amp; Payouts</span>
              <span className="px-2 py-0.5 rounded-full bg-[#FAF7F2] border border-[#E7D5BC] text-[11px] font-bold">
                {payouts.length}
              </span>
            </button>
          </div>

          {/* TAB 1: MY PRODUCTS & INVENTORY */}
          {activeTab === 'products' && (
            <div className="p-6">
              <div className="flex flex-wrap items-center justify-between gap-4 mb-5">
                <div>
                  <h2 className="text-lg font-black text-[#1D1917]">Product &amp; Inventory Manager</h2>
                  <p className="text-xs text-[#78716C]">
                    Add products with photos, adjust inventory stock inline, or update product specs in real time.
                  </p>
                </div>
                <button
                  type="button"
                  onClick={openCreateForm}
                  className="px-4 py-2.5 bg-[#B5532E] hover:bg-[#9E4524] text-white rounded-xl text-xs font-bold shadow-xs flex items-center gap-2 cursor-pointer border-0"
                >
                  <i className="fas fa-plus"></i>
                  <span>Add New Product</span>
                </button>
              </div>

              <div className="overflow-x-auto border border-[#E7D5BC] rounded-2xl">
                <table className="w-full text-left text-xs text-[#4A423D]">
                  <thead className="bg-[#FAF7F2] text-[#1D1917] font-bold uppercase text-[10px] tracking-wider border-b border-[#E7D5BC]">
                    <tr>
                      <th className="p-3.5">Product</th>
                      <th className="p-3.5">Type &amp; Features</th>
                      <th className="p-3.5">Price</th>
                      <th className="p-3.5">Inventory Stock</th>
                      <th className="p-3.5 text-right">Actions</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[#E7D5BC]/60">
                    {loading ? (
                      <tr>
                        <td colSpan={5} className="p-8 text-center text-[#78716C]">
                          <i className="fas fa-spinner fa-spin mr-2"></i> Loading your catalog...
                        </td>
                      </tr>
                    ) : products.length === 0 ? (
                      <tr>
                        <td colSpan={5} className="p-10 text-center text-[#78716C]">
                          <div className="w-12 h-12 rounded-2xl bg-[#FAF7F2] text-[#B5532E] flex items-center justify-center mx-auto mb-3 text-lg border border-[#E7D5BC]">
                            <i className="fas fa-box-open"></i>
                          </div>
                          <p className="font-bold text-[#1D1917] text-sm mb-1">No products listed in your store yet</p>
                          <p className="text-xs text-[#78716C] mb-4">
                            Add your catalog items with rich descriptions, specs, and multiple photos.
                          </p>
                          <button
                            type="button"
                            onClick={openCreateForm}
                            className="inline-flex items-center gap-2 px-5 py-2.5 bg-[#B5532E] hover:bg-[#9E4524] text-white text-xs font-extrabold rounded-xl shadow-xs cursor-pointer border-0"
                          >
                            <i className="fas fa-plus"></i>
                            <span>Add Your First Product</span>
                          </button>
                        </td>
                      </tr>
                    ) : (
                      products.map((prod) => (
                        <tr key={prod.id} className="hover:bg-[#FAF7F2]/60 transition-colors">
                          <td className="p-3.5">
                            <div className="flex items-center gap-3">
                              <img
                                src={prod.image}
                                alt={prod.title}
                                className="w-12 h-12 rounded-xl object-cover border border-[#E7D5BC] shrink-0"
                              />
                              <div>
                                <div className="font-bold text-[#1D1917]">{prod.title}</div>
                                <div className="text-[11px] text-[#78716C] font-mono">{prod.sku || prod.id.slice(0, 8)}</div>
                              </div>
                            </div>
                          </td>
                          <td className="p-3.5">
                            <div className="flex flex-col gap-1">
                              <span
                                className={`inline-block px-2 py-0.5 rounded text-[10px] font-bold w-max ${
                                  prod.type === 'digital' ? 'bg-purple-50 text-purple-700' : 'bg-amber-50 text-[#B5532E]'
                                }`}
                              >
                                {prod.type === 'digital' ? 'Digital' : 'Physical'}
                              </span>
                              {prod.isPreorder && (
                                <span className="inline-block px-2 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-amber-800 w-max">
                                  Pre-Order
                                </span>
                              )}
                            </div>
                          </td>
                          <td className="p-3.5 font-black text-[#1D1917]">
                            ₦{Number(prod.priceNgn).toLocaleString()}
                          </td>
                          <td className="p-3.5">
                            <div className="flex items-center gap-1.5">
                              <input
                                type="number"
                                min="0"
                                value={stockDrafts[prod.id] ?? String(prod.stockLeft)}
                                onChange={(e) =>
                                  setStockDrafts((prev) => ({ ...prev, [prod.id]: e.target.value }))
                                }
                                className="w-16 px-2 py-1 rounded-lg bg-[#FAF7F2] border border-[#E7D5BC] text-xs font-bold text-[#1D1917]"
                              />
                              <button
                                type="button"
                                onClick={() => handleStockUpdate(prod.id)}
                                className="px-2.5 py-1 rounded-lg bg-[#1D1917] text-white text-[11px] font-bold cursor-pointer border-0 hover:bg-[#B5532E]"
                              >
                                Save
                              </button>
                            </div>
                          </td>
                          <td className="p-3.5 text-right space-x-2 whitespace-nowrap">
                            <button
                              type="button"
                              onClick={() => {
                                setEditingProduct(prod);
                                setShowProductForm(true);
                              }}
                              className="px-2.5 py-1 rounded-lg bg-[#FAF7F2] border border-[#E7D5BC] text-[11px] font-bold text-[#1D1917] hover:border-[#B5532E] cursor-pointer"
                            >
                              Edit
                            </button>
                            <Link
                              href={`/product/${prod.id}`}
                              className="inline-block px-2.5 py-1 rounded-lg bg-[#FAF7F2] border border-[#E7D5BC] text-[11px] font-bold text-[#B5532E] no-underline"
                            >
                              View
                            </Link>
                            <button
                              type="button"
                              onClick={() => handleDeleteProduct(prod.id, prod.title)}
                              className="px-2.5 py-1 rounded-lg bg-rose-50 border border-rose-200 text-[11px] font-bold text-rose-700 cursor-pointer"
                            >
                              Delete
                            </button>
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          )}

          {/* TAB 2: FULFILLMENT & ORDERS */}
          {activeTab === 'orders' && (
            <div className="p-6">
              <h2 className="text-lg font-black text-[#1D1917] mb-1">Fulfillment &amp; Customer Orders</h2>
              <p className="text-xs text-[#78716C] mb-5">
                Pack verified items and update courier dispatch status for buyer tracking.
              </p>

              {orders.length === 0 ? (
                <div className="p-10 rounded-2xl border border-dashed border-[#E7D5BC] text-center text-xs text-[#78716C]">
                  <i className="fas fa-truck-fast text-2xl text-[#E7D5BC] mb-2 block"></i>
                  No customer orders for your store yet.
                </div>
              ) : (
                <div className="space-y-3">
                  {orders.map((ord) => (
                    <div
                      key={ord.orderNumber}
                      className="p-4 rounded-2xl bg-[#FAF7F2] border border-[#E7D5BC] flex flex-col sm:flex-row sm:items-center justify-between gap-4"
                    >
                      <div className="space-y-1">
                        <div className="flex flex-wrap items-center gap-2">
                          <span className="font-mono font-black text-xs text-[#1D1917]">{ord.orderNumber}</span>
                          <span className="px-2 py-0.5 rounded-full bg-white border border-[#E7D5BC] text-[10px] font-bold uppercase text-[#B5532E]">
                            {ord.status.replace(/_/g, ' ')}
                          </span>
                        </div>
                        <div className="text-xs text-[#78716C]">
                          Buyer: <strong className="text-[#1D1917]">{ord.buyerName}</strong> &bull; {ord.buyerCity} &bull;{' '}
                          <strong className="text-[#1D1917]">₦{Number(ord.totalNgn).toLocaleString()}</strong>
                        </div>
                        <div className="text-[11px] text-[#78716C]">
                          {ord.items.map((i) => `${i.qty}x ${i.title}`).join(', ')}
                        </div>
                      </div>

                      <div className="flex items-center gap-2 shrink-0">
                        <select
                          value={ord.status}
                          onChange={(e) => handleOrderStatusChange(ord.orderNumber, e.target.value)}
                          className="px-3 py-2 rounded-xl bg-white border border-[#E7D5BC] text-xs font-bold text-[#1D1917]"
                        >
                          <option value="confirmed">Confirmed</option>
                          <option value="packing">Packing</option>
                          <option value="ready_to_ship">Ready to Ship</option>
                          <option value="in_transit">In Transit</option>
                          <option value="delivered">Delivered</option>
                        </select>
                      </div>
                    </div>
                  ))}
                </div>
              )}
            </div>
          )}

          {/* TAB 3: STORE & BANK PAYOUT ACCOUNTS */}
          {activeTab === 'settings' && (
            <form onSubmit={handleSaveProfile} className="p-6 space-y-6">
              <div>
                <h2 className="text-lg font-black text-[#1D1917] mb-1">Store Profile &amp; Bank Payout Accounts</h2>
                <p className="text-xs text-[#78716C]">
                  Configure your store details and verified Nigerian bank account for Paystack settlements.
                </p>
              </div>

              <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Store / Business Name *</label>
                  <input
                    type="text"
                    required
                    value={storeName}
                    onChange={(e) => setStoreName(e.target.value)}
                    className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Store Manager Name</label>
                  <input
                    type="text"
                    value={ownerName}
                    onChange={(e) => setOwnerName(e.target.value)}
                    className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Phone / WhatsApp</label>
                  <input
                    type="text"
                    value={phone}
                    onChange={(e) => setPhone(e.target.value)}
                    className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Support Email</label>
                  <input
                    type="email"
                    value={supportEmail}
                    onChange={(e) => setSupportEmail(e.target.value)}
                    className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Operating Hub City</label>
                  <input
                    type="text"
                    value={city}
                    onChange={(e) => setCity(e.target.value)}
                    className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] text-sm"
                  />
                </div>
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Nigerian Settlement Bank *</label>
                  <select
                    value={bankName}
                    onChange={(e) => setBankName(e.target.value)}
                    className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] text-sm font-medium"
                  >
                    {NIGERIAN_BANKS.map((bank) => (
                      <option key={bank} value={bank}>
                        {bank}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">NUBAN Account Number (10 Digits) *</label>
                  <input
                    type="text"
                    required
                    value={accountNumber}
                    onChange={(e) => setAccountNumber(e.target.value)}
                    placeholder="0123456789"
                    className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] text-sm font-mono"
                  />
                </div>
                <div>
                  <label className="block text-xs font-bold text-[#1D1917] mb-1">Beneficiary Account Name</label>
                  <input
                    type="text"
                    value={accountName}
                    onChange={(e) => setAccountName(e.target.value)}
                    placeholder="Account holder name"
                    className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] text-sm"
                  />
                </div>
              </div>

              <div>
                <label className="block text-xs font-bold text-[#1D1917] mb-1">Store Bio / Catalog Summary</label>
                <textarea
                  rows={3}
                  value={description}
                  onChange={(e) => setDescription(e.target.value)}
                  className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] text-sm resize-none"
                />
              </div>

              <button
                type="submit"
                disabled={savingProfile}
                className="px-6 py-3 rounded-xl bg-[#B5532E] hover:bg-[#9E4524] text-white text-xs font-black cursor-pointer border-0 apple-pressable"
              >
                {savingProfile ? 'Saving...' : 'Save Store & Bank Account Details'}
              </button>
            </form>
          )}

          {/* TAB 4: SETTLEMENTS & PAYOUTS */}
          {activeTab === 'payouts' && (
            <div className="p-6">
              <div className="flex flex-wrap items-center justify-between gap-4 mb-5">
                <div>
                  <h2 className="text-lg font-black text-[#1D1917]">Settlements &amp; Payout Ledger</h2>
                  <p className="text-xs text-[#78716C]">
                    Available Balance: <strong className="text-emerald-700">₦{Number(kpis.availableBalanceNgn).toLocaleString()}</strong>
                  </p>
                </div>
                <button
                  type="button"
                  onClick={() => setShowPayoutModal(true)}
                  className="px-4 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold cursor-pointer border-0"
                >
                  <i className="fas fa-money-bill-transfer mr-1.5"></i> Request Withdrawal
                </button>
              </div>

              {payouts.length === 0 ? (
                <div className="p-10 rounded-2xl border border-dashed border-[#E7D5BC] text-center text-xs text-[#78716C]">
                  No payout withdrawals requested yet.
                </div>
              ) : (
                <div className="overflow-x-auto border border-[#E7D5BC] rounded-2xl">
                  <table className="w-full text-left text-xs">
                    <thead className="bg-[#FAF7F2] border-b border-[#E7D5BC] font-bold uppercase text-[10px] text-[#1D1917]">
                      <tr>
                        <th className="p-3">Reference</th>
                        <th className="p-3">Destination Bank</th>
                        <th className="p-3">Amount</th>
                        <th className="p-3">Status</th>
                        <th className="p-3">Date</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-[#E7D5BC]/60">
                      {payouts.map((pay) => (
                        <tr key={pay.id}>
                          <td className="p-3 font-mono font-bold text-[#1D1917]">{pay.reference}</td>
                          <td className="p-3">{pay.bankName} ({pay.accountNumber})</td>
                          <td className="p-3 font-black text-emerald-700">₦{Number(pay.amountNgn).toLocaleString()}</td>
                          <td className="p-3 uppercase font-bold text-[10px] text-[#B5532E]">{pay.status}</td>
                          <td className="p-3 text-[#78716C]">{pay.createdAt}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          )}
        </div>
      </div>

      {/* Withdrawal Modal */}
      {showPayoutModal && (
        <div className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
          <div className="bg-white rounded-3xl max-w-md w-full p-6 border border-[#E7D5BC] shadow-xl">
            <div className="flex items-center justify-between mb-4">
              <h3 className="text-base font-black text-[#1D1917]">Withdraw Store Balance</h3>
              <button
                type="button"
                onClick={() => setShowPayoutModal(false)}
                className="text-[#78716C] hover:text-[#1D1917] text-lg font-bold border-0 bg-transparent cursor-pointer"
              >
                ×
              </button>
            </div>
            <p className="text-xs text-[#78716C] mb-4">
              Available Balance: <strong className="text-emerald-700">₦{Number(kpis.availableBalanceNgn).toLocaleString()}</strong>
            </p>
            <form onSubmit={handleRequestPayout} className="space-y-4">
              <div>
                <label className="block text-xs font-bold text-[#1D1917] mb-1">Amount to Withdraw (₦) *</label>
                <input
                  type="number"
                  min="1"
                  required
                  value={withdrawAmount}
                  onChange={(e) => setWithdrawAmount(e.target.value)}
                  placeholder="Enter amount in Naira"
                  className="w-full px-3.5 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] text-sm font-bold"
                />
              </div>
              <div className="flex gap-2">
                <button
                  type="button"
                  onClick={() => setShowPayoutModal(false)}
                  className="flex-1 py-2.5 rounded-xl bg-[#FAF7F2] border border-[#E7D5BC] text-xs font-bold text-[#1D1917] cursor-pointer"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={requestingPayout}
                  className="flex-1 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold cursor-pointer border-0"
                >
                  {requestingPayout ? 'Submitting...' : 'Confirm Withdrawal'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </section>
  );
}
