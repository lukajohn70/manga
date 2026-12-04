'use client';

import * as React from 'react';
import { useState, useEffect, Suspense } from 'react';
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

function LoginContent() {
  const router = useRouter();
  const searchParams = useSearchParams();
  const shouldReduceMotion = useReducedMotion();
  const { user, loginCustomer, cartCount, wishlistCount } = useStore();

  const redirectTarget = searchParams.get('redirect') || '/account';
  const urlToken = searchParams.get('token') || '';
  const urlEmail = searchParams.get('email') || '';
  const urlTab = searchParams.get('tab');

  // Toggle state for sliding panel
  const [isActive, setIsActive] = useState(urlTab === 'register');
  const [isForgotMode, setIsForgotMode] = useState(urlTab === 'forgot' || Boolean(urlToken));

  // Sign In State
  const [loginEmail, setLoginEmail] = useState(urlEmail);
  const [loginPassword, setLoginPassword] = useState('');

  // Register State
  const [regName, setRegName] = useState('');
  const [regPhone, setRegPhone] = useState('');
  const [regEmail, setRegEmail] = useState('');
  const [regPassword, setRegPassword] = useState('');

  // Forgot / Reset password state
  const [resetStep, setResetStep] = useState<'request' | 'confirm'>(urlToken ? 'confirm' : 'request');
  const [forgotEmail, setForgotEmail] = useState(urlEmail);
  const [resetToken, setResetToken] = useState(urlToken);
  const [newPassword, setNewPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');

  const [error, setError] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);

  // Redirect if already authenticated
  useEffect(() => {
    if (user) {
      if (user.role === 'ADMIN') {
        router.push('/admin');
      } else if (user.role === 'VENDOR') {
        router.push('/sell');
      } else {
        router.push(redirectTarget);
      }
    }
  }, [user, router, redirectTarget]);

  // Primary Login
  const handleLoginSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!loginEmail.trim() || !loginPassword.trim()) {
      setError('Please provide your email address and password.');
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
          action: 'login',
          email: loginEmail.trim(),
          password: loginPassword,
        }),
      });

      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Authentication failed. Please check your credentials.');
      }

      loginCustomer(
        data.user.email,
        data.user.name,
        data.user.phone || '+234 800 000 0000',
        data.user.role || 'BUYER',
        data.token
      );

      if (data.user.role === 'ADMIN') {
        router.push('/admin');
      } else if (data.user.role === 'VENDOR') {
        router.push('/sell');
      } else {
        router.push(redirectTarget);
      }
    } catch (err: any) {
      setError(err.message || 'Authentication failed. Please check your credentials.');
    } finally {
      setLoading(false);
    }
  };

  // Register Customer Submit
  const handleRegisterSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!regEmail.trim() || !regPassword.trim() || !regName.trim()) {
      setError('Please fill in your name, email, and password.');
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
          action: 'register',
          name: regName.trim(),
          email: regEmail.trim(),
          phone: regPhone.trim() || '+234 800 000 0000',
          password: regPassword,
          role: 'BUYER',
        }),
      });

      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Registration failed.');
      }

      loginCustomer(
        data.user.email,
        data.user.name,
        data.user.phone || '+234 800 000 0000',
        'BUYER',
        data.token
      );

      router.push(redirectTarget);
    } catch (err: any) {
      setError(err.message || 'Registration failed. Please try again.');
    } finally {
      setLoading(false);
    }
  };

  // Forgot password submit (Step 1: Request reset link & token)
  const handleForgotSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!forgotEmail.trim()) {
      setError('Please provide your account email.');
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
          action: 'forgot-password',
          email: forgotEmail.trim(),
          portal: 'account',
        }),
      });

      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Failed to request password reset.');
      }

      if (data.resetToken) {
        setResetToken(data.resetToken);
      }
      setSuccessMessage(data.message || 'If an account exists, a password reset link has been dispatched.');
      setResetStep('confirm');
    } catch (err: any) {
      setError(err.message || 'Failed to request password reset.');
    } finally {
      setLoading(false);
    }
  };

  // Confirm reset password (Step 2: Apply single-use token + new password)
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

      setLoginEmail(data.email || forgotEmail.trim());
      setLoginPassword('');
      setNewPassword('');
      setConfirmPassword('');
      setResetToken('');
      setResetStep('request');
      setIsForgotMode(false);
      setSuccessMessage('Password updated successfully. You can now sign in.');
    } catch (err: any) {
      setError(err.message || 'Failed to reset password.');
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
          <div className={`auth-container ${isActive ? 'active' : ''}`} id="customerAuthContainer">
            
            {/* =========================================================
                PANEL 1: SIGN UP (CREATE BUYER ACCOUNT)
                ========================================================= */}
            <div className="auth-form-container auth-sign-up">
              <form onSubmit={handleRegisterSubmit}>
                <div className="mb-3 text-center">
                  <MangaLogo height={34} />
                </div>

                <h2 className="text-xl font-extrabold text-[#1D1917] tracking-tight mb-1 font-serif">
                  Join Manga Marketsquare
                </h2>
                <p className="text-xs text-[#78716C] mb-4">
                  100% escrow protection & nationwide fast delivery
                </p>

                {error && (
                  <div className="w-full p-2 mb-2 rounded-lg bg-red-50 text-red-700 text-xs text-left">
                    {error}
                  </div>
                )}

                <div className="auth-input-group">
                  <input
                    type="text"
                    required
                    className="auth-input"
                    placeholder="Full Legal Name"
                    value={regName}
                    onChange={(e) => setRegName(e.target.value)}
                  />
                </div>

                <div className="auth-input-group">
                  <input
                    type="email"
                    required
                    className="auth-input"
                    placeholder="Email Address"
                    value={regEmail}
                    onChange={(e) => setRegEmail(e.target.value)}
                  />
                </div>

                <div className="auth-input-group">
                  <input
                    type="tel"
                    className="auth-input"
                    placeholder="Mobile Phone (+234 803 000 0000)"
                    value={regPhone}
                    onChange={(e) => setRegPhone(e.target.value)}
                  />
                </div>

                <div className="auth-input-group">
                  <input
                    type="password"
                    required
                    className="auth-input"
                    placeholder="Password (minimum 8 characters)"
                    value={regPassword}
                    onChange={(e) => setRegPassword(e.target.value)}
                  />
                </div>

                <button type="submit" disabled={loading} className="auth-submit-btn">
                  {loading ? 'Creating Account...' : 'Create Account & Start Shopping'}
                </button>
              </form>
            </div>

            {/* =========================================================
                PANEL 2: SIGN IN / FORGOT PASSWORD (BUYER ACCOUNT)
                ========================================================= */}
            <div className="auth-form-container auth-sign-in">
              <AnimatePresence mode="wait" initial={false}>
                {isForgotMode ? (
                  <motion.form
                    key={`buyer-forgot-${resetStep}`}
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
                      Reset Your Password
                    </h2>
                    <p className="text-xs text-[#78716C] mb-4">
                      {resetStep === 'request'
                        ? 'Enter your email to receive a secure password reset link'
                        : 'Enter your reset token and choose a new password'}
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
                            placeholder="Enter your account email"
                            value={forgotEmail}
                            onChange={(e) => setForgotEmail(e.target.value)}
                          />
                        </div>

                        <button type="submit" disabled={loading} className="auth-submit-btn">
                          {loading ? 'Sending link...' : 'Send Reset Link'}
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
                            ← Return to Sign In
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
                            placeholder="Account Email"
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
                          {loading ? 'Updating Password...' : 'Update Password →'}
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
                    key="buyer-signin"
                    onSubmit={handleLoginSubmit}
                    initial={shouldReduceMotion ? { opacity: 0 } : { opacity: 0, x: -10 }}
                    animate={{ opacity: 1, x: 0 }}
                    exit={shouldReduceMotion ? { opacity: 0 } : { opacity: 0, x: 10 }}
                    transition={panelTransition}
                  >
                    <div className="mb-3 text-center">
                      <MangaLogo height={34} />
                    </div>

                    <h2 className="text-xl font-extrabold text-[#1D1917] tracking-tight mb-1 font-serif">
                      Sign In to Manga
                    </h2>
                    <p className="text-xs text-[#78716C] mb-4">
                      Access your orders, track shipments & saved wishlist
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

                    <div className="auth-input-group">
                      <input
                        type="email"
                        required
                        className="auth-input"
                        placeholder="Email address"
                        value={loginEmail}
                        onChange={(e) => setLoginEmail(e.target.value)}
                      />
                    </div>

                    <div className="auth-input-group">
                      <input
                        type="password"
                        required
                        className="auth-input"
                        placeholder="Password"
                        value={loginPassword}
                        onChange={(e) => setLoginPassword(e.target.value)}
                      />
                    </div>

                    <div className="w-full flex justify-end items-center text-xs mt-1 mb-2">
                      <button
                        type="button"
                        onClick={() => {
                          setIsForgotMode(true);
                          setResetStep('request');
                          if (loginEmail.trim()) setForgotEmail(loginEmail.trim());
                          setError(null);
                          setSuccessMessage(null);
                        }}
                        className="text-[#78716C] hover:text-[#B5532E] text-[11px] font-semibold hover:underline bg-transparent border-0 cursor-pointer p-0"
                      >
                        Forgot password?
                      </button>
                    </div>

                    <button type="submit" disabled={loading} className="auth-submit-btn">
                      {loading ? 'Signing In...' : 'Sign In to Account →'}
                    </button>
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
                    Already have a Manga customer account? Sign in to view saved wishlist items, track orders, and checkout faster.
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
                  <h1>Hello, Shopper!</h1>
                  <p>
                    New to Manga? Register today for verified genuine products, full Providus escrow buyer protection, and fast delivery.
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
                    Create Account
                  </button>
                </div>
              </div>
            </div>

          </div>
        </div>
      </main>

      <Footer />
    </div>
  );
}

export default function LoginPage() {
  return (
    <Suspense fallback={<div className="min-h-screen flex items-center justify-center">Loading...</div>}>
      <LoginContent />
    </Suspense>
  );
}
