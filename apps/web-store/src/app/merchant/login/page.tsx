'use client';

import * as React from 'react';
import { useState, useEffect, Suspense } from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { AnimatePresence, motion, useReducedMotion } from 'motion/react';
import { useStore } from '../../../context/StoreContext';
import { Header } from '../../../components/Header';
import { Footer } from '../../../components/Footer';
import { MangaLogo } from '../../../components/MangaLogo';

function getCsrfTokenFromCookie(): string | undefined {
  if (typeof document === 'undefined') return undefined;
  const match = document.cookie.match(/(?:^|;\s*)manga_csrf=([^;]+)/);
  return match ? decodeURIComponent(match[1]) : undefined;
}

function MerchantLoginContent() {
  const router = useRouter();
  const searchParams = useSearchParams();
  const shouldReduceMotion = useReducedMotion();
  const { user, loginCustomer, cartCount, wishlistCount } = useStore();

  const redirectTarget = searchParams.get('redirect') || '/sell';
  const urlToken = searchParams.get('token') || '';
  const urlEmail = searchParams.get('email') || '';
  const urlTab = searchParams.get('tab');

  // Toggle state for sliding panel (false = Merchant Sign In, true = Register Store)
  const [isActive, setIsActive] = useState(urlTab === 'register');
  const [isForgotMode, setIsForgotMode] = useState(urlTab === 'forgot' || Boolean(urlToken));

  // Sign In State
  const [email, setEmail] = useState(urlEmail);
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);

  // Register Merchant Store State
  const [regBusinessName, setRegBusinessName] = useState('');
  const [regOwnerName, setRegOwnerName] = useState('');
  const [regEmail, setRegEmail] = useState('');
  const [regPhone, setRegPhone] = useState('');
  const [regPassword, setRegPassword] = useState('');

  // Forgot / Reset Password State
  const [resetStep, setResetStep] = useState<'request' | 'confirm'>(urlToken ? 'confirm' : 'request');
  const [forgotEmail, setForgotEmail] = useState(urlEmail);
  const [resetToken, setResetToken] = useState(urlToken);
  const [newPassword, setNewPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);
  const [roleMismatch, setRoleMismatch] = useState(false);

  // Redirect any already signed-in user to their designated dashboard
  useEffect(() => {
    if (!user) return;
    if (user.role === 'VENDOR') {
      router.push(redirectTarget);
    } else if (user.role === 'ADMIN') {
      router.push('/admin');
    } else {
      router.push('/account');
    }
  }, [user, router, redirectTarget]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!email.trim() || !password.trim()) {
      setError('Please provide your merchant account email and password.');
      return;
    }
    setError(null);
    setSuccessMessage(null);
    setRoleMismatch(false);
    setLoading(true);

    try {
      const csrfToken = getCsrfTokenFromCookie();
      const res = await fetch('/api/auth', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          ...(csrfToken ? { 'x-csrf-token': csrfToken } : {}),
        },
        body: JSON.stringify({
          action: 'merchant-login',
          email: email.trim(),
          password,
        }),
      });

      const data = await res.json();
      if (!res.ok || !data.success) {
        if (data.roleMismatch) {
          setRoleMismatch(true);
        }
        throw new Error(data.message || 'Merchant authentication failed. Please verify your credentials.');
      }

      loginCustomer(
        data.user.email,
        data.user.name,
        data.user.phone || '+234 800 000 0000',
        data.user.role,
        data.token
      );

      router.push(redirectTarget);
    } catch (err: any) {
      setError(err.message || 'Merchant authentication failed. Please check credentials.');
    } finally {
      setLoading(false);
    }
  };

  const handleRegisterStore = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!regBusinessName.trim() || !regOwnerName.trim() || !regEmail.trim() || !regPassword) {
      setError('Please fill in your store name, owner name, business email, and password.');
      return;
    }
    setError(null);
    setSuccessMessage(null);
    setRoleMismatch(false);
    setLoading(true);

    try {
      const csrfToken = getCsrfTokenFromCookie();
      const res = await fetch('/api/vendor/register', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          ...(csrfToken ? { 'x-csrf-token': csrfToken } : {}),
        },
        body: JSON.stringify({
          businessName: regBusinessName.trim(),
          ownerName: regOwnerName.trim(),
          email: regEmail.trim(),
          phone: regPhone.trim() || '+234 800 000 0000',
          password: regPassword,
        }),
      });

      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Unable to register merchant store.');
      }

      // Sign in immediately as the newly registered merchant
      const loginRes = await fetch('/api/auth', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          ...(csrfToken ? { 'x-csrf-token': csrfToken } : {}),
        },
        body: JSON.stringify({
          action: 'merchant-login',
          email: regEmail.trim(),
          password: regPassword,
        }),
      });

      const loginData = await loginRes.json();
      if (loginRes.ok && loginData.success) {
        loginCustomer(
          loginData.user.email,
          loginData.user.name,
          loginData.user.phone || '+234 800 000 0000',
          loginData.user.role,
          loginData.token
        );
        router.push(redirectTarget);
        return;
      }

      setEmail(regEmail.trim());
      setIsActive(false);
      setSuccessMessage(data.message || 'Merchant store registered! Please sign in to access your console.');
    } catch (err: any) {
      setError(err.message || 'Merchant store registration failed. Please try again.');
    } finally {
      setLoading(false);
    }
  };

  const handleForgotSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!forgotEmail.trim()) {
      setError('Please provide your merchant account email.');
      return;
    }
    setError(null);
    setSuccessMessage(null);
    setRoleMismatch(false);
    setLoading(true);

    try {
      const csrfToken = getCsrfTokenFromCookie();
      const res = await fetch('/api/auth', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          ...(csrfToken ? { 'x-csrf-token': csrfToken } : {}),
        },
        body: JSON.stringify({
          action: 'forgot-password',
          email: forgotEmail.trim(),
          portal: 'merchant',
        }),
      });

      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Failed to request merchant password reset.');
      }

      if (data.resetToken) {
        setResetToken(data.resetToken);
      }
      setSuccessMessage(
        data.message || 'If a merchant account exists, a password reset link has been dispatched.'
      );
      setResetStep('confirm');
    } catch (err: any) {
      setError(err.message || 'Failed to request password reset.');
    } finally {
      setLoading(false);
    }
  };

  const handleResetConfirmSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!resetToken.trim() || !newPassword) {
      setError('Please enter your reset token and new password.');
      return;
    }
    if (newPassword !== confirmPassword) {
      setError('Passwords do not match.');
      return;
    }
    if (newPassword.length < 8 || !/[a-zA-Z]/.test(newPassword) || !/[0-9]/.test(newPassword)) {
      setError('Password must be at least 8 characters and include both letters and numbers.');
      return;
    }

    setError(null);
    setSuccessMessage(null);
    setLoading(true);

    try {
      const csrfToken = getCsrfTokenFromCookie();
      const res = await fetch('/api/auth', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          ...(csrfToken ? { 'x-csrf-token': csrfToken } : {}),
        },
        body: JSON.stringify({
          action: 'reset-password',
          email: forgotEmail.trim(),
          token: resetToken.trim(),
          password: newPassword,
        }),
      });

      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Invalid or expired password reset token.');
      }

      setEmail(data.email || forgotEmail.trim());
      setPassword('');
      setNewPassword('');
      setConfirmPassword('');
      setResetToken('');
      setResetStep('request');
      setIsForgotMode(false);
      setSuccessMessage('Merchant password updated. You can now sign in to your console.');
    } catch (err: any) {
      setError(err.message || 'Failed to update merchant password.');
    } finally {
      setLoading(false);
    }
  };

  const panelTransition = shouldReduceMotion
    ? { duration: 0.15 }
    : { duration: 0.22, ease: [0.23, 1, 0.32, 1] as const };

  return (
    <div className="min-h-screen flex flex-col bg-[#FAF7F2] text-[#1D1917]">
      <Header cartCount={cartCount} wishlistCount={wishlistCount} />

      <main className="flex-1 py-10 sm:py-14 flex items-center justify-center">
        <div className="auth-page-wrapper w-full max-w-5xl">
          <div className={`auth-container ${isActive ? 'active' : ''}`} id="merchantAuthContainer">

            {/* =========================================================
                PANEL 1: REGISTER MERCHANT STORE
                ========================================================= */}
            <div className="auth-form-container auth-sign-up">
              <form onSubmit={handleRegisterStore}>
                <div className="mb-3 text-center">
                  <MangaLogo height={34} />
                </div>

                <h2 className="text-xl font-extrabold text-[#1D1917] tracking-tight mb-1 font-serif">
                  Open Your Store
                </h2>
                <p className="text-xs text-[#78716C] mb-3">
                  Sell nationwide with verified Providus escrow payouts
                </p>

                {error && isActive && (
                  <div className="w-full p-2 mb-2 rounded-lg bg-red-50 text-red-700 text-xs text-left">
                    {error}
                  </div>
                )}

                <div className="auth-input-group">
                  <input
                    type="text"
                    required
                    className="auth-input"
                    placeholder="Store / Business Name"
                    value={regBusinessName}
                    onChange={(e) => setRegBusinessName(e.target.value)}
                  />
                </div>

                <div className="auth-input-group">
                  <input
                    type="text"
                    required
                    className="auth-input"
                    placeholder="Owner / Contact Person Name"
                    value={regOwnerName}
                    onChange={(e) => setRegOwnerName(e.target.value)}
                  />
                </div>

                <div className="auth-input-group">
                  <input
                    type="email"
                    required
                    className="auth-input"
                    placeholder="Business Email Address"
                    value={regEmail}
                    onChange={(e) => setRegEmail(e.target.value)}
                  />
                </div>

                <div className="auth-input-group">
                  <input
                    type="tel"
                    className="auth-input"
                    placeholder="Business Phone (+234 803 000 0000)"
                    value={regPhone}
                    onChange={(e) => setRegPhone(e.target.value)}
                  />
                </div>

                <div className="auth-input-group">
                  <input
                    type="password"
                    required
                    className="auth-input"
                    placeholder="Password (8+ chars, letters & numbers)"
                    value={regPassword}
                    onChange={(e) => setRegPassword(e.target.value)}
                  />
                </div>

                <button type="submit" disabled={loading} className="auth-submit-btn">
                  {loading ? 'Registering Store...' : 'Register Store & Launch Console'}
                </button>
              </form>
            </div>

            {/* =========================================================
                PANEL 2: MERCHANT SIGN IN / FORGOT PASSWORD
                ========================================================= */}
            <div className="auth-form-container auth-sign-in">
              <AnimatePresence mode="wait" initial={false}>
                {isForgotMode ? (
                  <motion.form
                    key={`merchant-forgot-${resetStep}`}
                    onSubmit={resetStep === 'request' ? handleForgotSubmit : handleResetConfirmSubmit}
                    initial={shouldReduceMotion ? { opacity: 0 } : { opacity: 0, x: 10 }}
                    animate={{ opacity: 1, x: 0 }}
                    exit={shouldReduceMotion ? { opacity: 0 } : { opacity: 0, x: -10 }}
                    transition={panelTransition}
                  >
                    <div className="mb-3 text-center">
                      <MangaLogo height={34} />
                    </div>

                    <h2 className="text-xl font-extrabold text-[#1D1917] tracking-tight mb-1 font-serif">
                      Reset Merchant Password
                    </h2>
                    <p className="text-xs text-[#78716C] mb-4">
                      {resetStep === 'request'
                        ? 'Enter your merchant email to receive a secure password reset link'
                        : 'Enter your reset token and set a new merchant password'}
                    </p>

                    {error && (
                      <div className="w-full p-2 mb-2 rounded-lg bg-red-50 text-red-700 text-xs text-left">
                        {error}
                      </div>
                    )}

                    {successMessage && (
                      <div className="w-full p-2 mb-2 rounded-lg bg-emerald-50 text-emerald-800 text-xs text-left">
                        {successMessage}
                      </div>
                    )}

                    {resetStep === 'request' ? (
                      <>
                        <div className="auth-input-group">
                          <input
                            type="email"
                            required
                            className="auth-input"
                            placeholder="Enter your merchant email"
                            value={forgotEmail}
                            onChange={(e) => setForgotEmail(e.target.value)}
                          />
                        </div>

                        <button type="submit" disabled={loading} className="auth-submit-btn">
                          {loading ? 'Sending link...' : 'Send Merchant Reset Link'}
                        </button>

                        <div className="w-full flex items-center justify-between text-xs mt-4">
                          <button
                            type="button"
                            onClick={() => {
                              setIsForgotMode(false);
                              setError(null);
                              setSuccessMessage(null);
                            }}
                            className="text-[#B5532E] font-semibold hover:underline bg-transparent border-0 cursor-pointer p-0"
                          >
                            ← Return to Merchant Sign In
                          </button>
                          <button
                            type="button"
                            onClick={() => {
                              setError(null);
                              setResetStep('confirm');
                            }}
                            className="text-[#78716C] hover:text-[#1D1917] hover:underline bg-transparent border-0 cursor-pointer p-0"
                          >
                            Have a reset token?
                          </button>
                        </div>
                      </>
                    ) : (
                      <>
                        <div className="auth-input-group">
                          <input
                            type="email"
                            required
                            className="auth-input"
                            placeholder="Merchant Account Email"
                            value={forgotEmail}
                            onChange={(e) => setForgotEmail(e.target.value)}
                          />
                        </div>

                        <div className="auth-input-group">
                          <input
                            type="text"
                            required
                            className="auth-input font-mono text-xs"
                            placeholder="Paste Reset Token"
                            value={resetToken}
                            onChange={(e) => setResetToken(e.target.value)}
                          />
                        </div>

                        <div className="auth-input-group">
                          <input
                            type="password"
                            required
                            className="auth-input"
                            placeholder="New Password (8+ chars, letters & numbers)"
                            value={newPassword}
                            onChange={(e) => setNewPassword(e.target.value)}
                          />
                        </div>

                        <div className="auth-input-group">
                          <input
                            type="password"
                            required
                            className="auth-input"
                            placeholder="Confirm New Password"
                            value={confirmPassword}
                            onChange={(e) => setConfirmPassword(e.target.value)}
                          />
                        </div>

                        <button type="submit" disabled={loading} className="auth-submit-btn">
                          {loading ? 'Updating Password...' : 'Update Merchant Password →'}
                        </button>

                        <div className="w-full flex items-center justify-between text-xs mt-4">
                          <button
                            type="button"
                            onClick={() => {
                              setError(null);
                              setSuccessMessage(null);
                              setResetStep('request');
                            }}
                            className="text-[#78716C] hover:text-[#1D1917] hover:underline bg-transparent border-0 cursor-pointer p-0"
                          >
                            ← Resend Link
                          </button>
                          <button
                            type="button"
                            onClick={() => {
                              setIsForgotMode(false);
                              setError(null);
                              setSuccessMessage(null);
                            }}
                            className="text-[#B5532E] font-semibold hover:underline bg-transparent border-0 cursor-pointer p-0"
                          >
                            Return to Sign In
                          </button>
                        </div>
                      </>
                    )}
                  </motion.form>
                ) : (
                  <motion.form
                    key="merchant-signin"
                    onSubmit={handleSubmit}
                    initial={shouldReduceMotion ? { opacity: 0 } : { opacity: 0, x: -10 }}
                    animate={{ opacity: 1, x: 0 }}
                    exit={shouldReduceMotion ? { opacity: 0 } : { opacity: 0, x: 10 }}
                    transition={panelTransition}
                  >
                    <div className="mb-3 text-center">
                      <MangaLogo height={34} />
                    </div>

                    <h2 className="text-xl font-extrabold text-[#1D1917] tracking-tight mb-1 font-serif">
                      Merchant Sign In
                    </h2>
                    <p className="text-xs text-[#78716C] mb-4">
                      Manage catalog items, fulfill orders & inspect Paystack escrow payouts
                    </p>

                    {error && !isActive && (
                      <div className="w-full p-2.5 mb-2.5 rounded-lg bg-red-50 text-red-700 text-xs text-left">
                        <div>{error}</div>
                        {roleMismatch && (
                          <div className="mt-2 pt-2 border-t border-red-200 flex flex-col gap-1">
                            <button
                              type="button"
                              onClick={() => {
                                setError(null);
                                setRoleMismatch(false);
                                setIsActive(true);
                              }}
                              className="text-left font-bold text-[#B5532E] hover:underline bg-transparent border-0 cursor-pointer p-0 text-xs"
                            >
                              → Register this account as a merchant store
                            </button>
                            <Link
                              href="/sell#register"
                              className="text-[#78716C] hover:text-[#1D1917] no-underline text-[11px]"
                            >
                              Complete full merchant onboarding on Seller Hub
                            </Link>
                          </div>
                        )}
                      </div>
                    )}

                    {successMessage && (
                      <div className="w-full p-2 mb-2 rounded-lg bg-emerald-50 text-emerald-800 text-xs text-left">
                        {successMessage}
                      </div>
                    )}

                    <div className="auth-input-group">
                      <input
                        type="email"
                        required
                        className="auth-input"
                        placeholder="Merchant account email"
                        value={email}
                        onChange={(e) => setEmail(e.target.value)}
                      />
                    </div>

                    <div className="auth-input-group relative">
                      <input
                        type={showPassword ? 'text' : 'password'}
                        required
                        className="auth-input pr-10"
                        placeholder="Password"
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                      />
                      <button
                        type="button"
                        onClick={() => setShowPassword(!showPassword)}
                        className="absolute right-3 top-1/2 -translate-y-1/2 text-[#78716C] hover:text-[#1D1917] bg-transparent border-0 cursor-pointer text-xs p-1"
                        aria-label={showPassword ? 'Hide password' : 'Show password'}
                      >
                        <i className={`fas ${showPassword ? 'fa-eye-slash' : 'fa-eye'}`}></i>
                      </button>
                    </div>

                    <div className="w-full flex justify-end items-center text-xs mt-1 mb-2">
                      <button
                        type="button"
                        onClick={() => {
                          setIsForgotMode(true);
                          setResetStep('request');
                          if (email.trim()) setForgotEmail(email.trim());
                          setError(null);
                          setSuccessMessage(null);
                          setRoleMismatch(false);
                        }}
                        className="text-[#78716C] hover:text-[#B5532E] text-[11px] font-semibold hover:underline bg-transparent border-0 cursor-pointer p-0"
                      >
                        Forgot password?
                      </button>
                    </div>

                    <button type="submit" disabled={loading} className="auth-submit-btn">
                      {loading ? 'Authenticating Merchant...' : 'Sign In as Merchant Partner →'}
                    </button>

                    <div className="mt-4 text-[11px] text-[#78716C]">
                      <Link href="/sell#faq" className="hover:text-[#B5532E] no-underline">
                        Merchant Benefits & FAQ
                      </Link>
                    </div>
                  </motion.form>
                )}
              </AnimatePresence>
            </div>

            {/* =========================================================
                SLIDING TOGGLE CONTAINER (CLAY GRADIENT OVERLAY)
                ========================================================= */}
            <div className="auth-toggle-container">
              <div className="auth-toggle">
                {/* Left Overlay Panel */}
                <div className="auth-toggle-panel auth-toggle-left">
                  <div className="mb-4">
                    <MangaLogo variant="light" height={36} />
                  </div>
                  <h1>Welcome Back!</h1>
                  <p>
                    Already have a verified Manga merchant store? Sign in to manage your inventory, customer orders, and bank settlements.
                  </p>
                  <button
                    type="button"
                    className="ghost-btn"
                    onClick={() => {
                      setIsActive(false);
                      setIsForgotMode(false);
                      setError(null);
                      setSuccessMessage(null);
                    }}
                  >
                    Sign In
                  </button>
                </div>

                {/* Right Overlay Panel */}
                <div className="auth-toggle-panel auth-toggle-right">
                  <div className="mb-4">
                    <MangaLogo variant="light" height={36} />
                  </div>
                  <h1>Grow on Manga!</h1>
                  <p>
                    Reach verified buyers across Nigeria with zero listing barriers and automated Providus escrow payouts.
                  </p>
                  <button
                    type="button"
                    className="ghost-btn"
                    onClick={() => {
                      setIsActive(true);
                      setIsForgotMode(false);
                      setError(null);
                      setSuccessMessage(null);
                    }}
                  >
                    Register Store
                  </button>
                </div>
              </div>
            </div>

          </div>
        </div>
      </main>

      <Footer cartCount={cartCount} wishlistCount={wishlistCount} />
    </div>
  );
}

export default function MerchantLoginPage() {
  return (
    <Suspense
      fallback={
        <div className="min-h-screen flex items-center justify-center bg-[#FAF7F2]">
          <div className="w-8 h-8 border-2 border-[#EAE3D9] border-t-[#B5532E] rounded-full animate-spin"></div>
        </div>
      }
    >
      <MerchantLoginContent />
    </Suspense>
  );
}
