'use client';

import * as React from 'react';
import { useState, useEffect, Suspense } from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { AnimatePresence, motion, useReducedMotion } from 'motion/react';
import { useStore } from '../../../context/StoreContext';
import { MangaLogo } from '../../../components/MangaLogo';

function getCsrfTokenFromCookie(): string | undefined {
  if (typeof document === 'undefined') return undefined;
  const match = document.cookie.match(/(?:^|;\s*)manga_csrf=([^;]+)/);
  return match ? decodeURIComponent(match[1]) : undefined;
}

function AdminLoginContent() {
  const router = useRouter();
  const searchParams = useSearchParams();
  const shouldReduceMotion = useReducedMotion();
  const { user, loginCustomer } = useStore();

  const redirectTarget = searchParams.get('redirect') || '/admin';
  const urlToken = searchParams.get('token') || '';
  const urlEmail = searchParams.get('email') || '';
  const urlMode = searchParams.get('mode');

  // Sliding panel state: false = Admin Sign In, true = Admin Password Reset
  const [isResetMode, setIsResetMode] = useState(Boolean(urlToken || urlMode === 'reset'));

  // Sign In State
  const [email, setEmail] = useState(urlEmail || 'lukajohn70@gmail.com');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  // Password Reset State
  const [resetStep, setResetStep] = useState<'request' | 'confirm'>(urlToken ? 'confirm' : 'request');
  const [resetEmail, setResetEmail] = useState(urlEmail || 'lukajohn70@gmail.com');
  const [resetToken, setResetToken] = useState(urlToken);
  const [newPassword, setNewPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [showNewPassword, setShowNewPassword] = useState(false);
  const [resetLoading, setResetLoading] = useState(false);
  const [resetError, setResetError] = useState<string | null>(null);
  const [resetSuccess, setResetSuccess] = useState<string | null>(null);
  const [signInNotice, setSignInNotice] = useState<string | null>(null);

  // If already authenticated as ADMIN, redirect immediately
  useEffect(() => {
    if (user && user.role === 'ADMIN') {
      router.push(redirectTarget);
    }
  }, [user, router, redirectTarget]);

  const openResetPanel = () => {
    setError(null);
    setResetError(null);
    setResetSuccess(null);
    if (email.trim()) {
      setResetEmail(email.trim());
    }
    setIsResetMode(true);
  };

  const openSignInPanel = () => {
    setResetError(null);
    setError(null);
    setIsResetMode(false);
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!email.trim() || !password.trim()) {
      setError('Please provide administrative credentials.');
      return;
    }
    setError(null);
    setSignInNotice(null);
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
          action: 'admin-login',
          email: email.trim(),
          password,
        }),
      });

      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Access denied: Invalid administrator credentials.');
      }

      if (data.user?.role !== 'ADMIN') {
        throw new Error('Access denied: Administrator privileges required.');
      }

      loginCustomer(
        data.user.email,
        data.user.name,
        data.user.phone || '+234 800 000 0000',
        'ADMIN',
        data.token
      );

      router.push(redirectTarget);
    } catch (err: any) {
      setError(err.message || 'Authentication failed. Please verify administrative credentials.');
    } finally {
      setLoading(false);
    }
  };

  const handleRequestReset = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!resetEmail.trim()) {
      setResetError('Please enter your administrator email address.');
      return;
    }
    setResetError(null);
    setResetSuccess(null);
    setResetLoading(true);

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
          email: resetEmail.trim(),
          portal: 'admin',
        }),
      });

      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Unable to send administrator reset link.');
      }

      if (data.resetToken) {
        setResetToken(data.resetToken);
      }
      setResetSuccess(
        data.message || 'If an administrator account exists, a reset link and token have been dispatched.'
      );
      setResetStep('confirm');
    } catch (err: any) {
      setResetError(err.message || 'Failed to initiate password reset.');
    } finally {
      setResetLoading(false);
    }
  };

  const handleConfirmReset = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!resetToken.trim() || !newPassword) {
      setResetError('Please enter the reset token and a new password.');
      return;
    }
    if (newPassword !== confirmPassword) {
      setResetError('Passwords do not match.');
      return;
    }
    if (newPassword.length < 8 || !/[a-zA-Z]/.test(newPassword) || !/[0-9]/.test(newPassword)) {
      setResetError('Password must be at least 8 characters and include both letters and numbers.');
      return;
    }

    setResetError(null);
    setResetSuccess(null);
    setResetLoading(true);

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
          email: resetEmail.trim(),
          token: resetToken.trim(),
          password: newPassword,
        }),
      });

      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Invalid or expired password reset token.');
      }

      const resolvedEmail = data.email || resetEmail.trim();
      setEmail(resolvedEmail);
      setPassword('');
      setNewPassword('');
      setConfirmPassword('');
      setResetToken('');
      setResetStep('request');
      setSignInNotice('Administrator password updated. Sign in with your new master password.');
      setIsResetMode(false);
    } catch (err: any) {
      setResetError(err.message || 'Failed to update administrator password.');
    } finally {
      setResetLoading(false);
    }
  };

  const stepTransition = shouldReduceMotion
    ? { duration: 0.15 }
    : { duration: 0.22, ease: [0.23, 1, 0.32, 1] as const };

  return (
    <div className="min-h-screen flex flex-col bg-[#161311] text-white font-sans selection:bg-[#B5532E] selection:text-white">
      {/* Top Security Bar */}
      <div className="border-b border-white/10 px-4 py-3 flex items-center justify-between bg-black/40">
        <div className="flex items-center gap-2 max-w-7xl mx-auto w-full">
          <div className="w-2.5 h-2.5 rounded-full bg-emerald-500 animate-pulse"></div>
          <span className="text-[11px] font-mono tracking-widest text-white/70 uppercase">
            Platform Gateway • Secure Environment
          </span>
          <span className="ml-auto text-[11px] font-mono text-white/40">
            Node: Production / Reverse Proxy
          </span>
        </div>
      </div>

      <main className="flex-1 flex flex-col items-center justify-center px-4 py-10">
        <div className="auth-page-wrapper w-full max-w-5xl !min-h-0 !py-4">
          <div
            className={`auth-container auth-container--dark ${isResetMode ? 'active' : ''}`}
            id="adminGateAuthContainer"
          >
            {/* =========================================================
                PANEL 1 (RIGHT WHEN ACTIVE): ADMIN PASSWORD RESET
                ========================================================= */}
            <div className="auth-form-container auth-sign-up">
              <form onSubmit={resetStep === 'request' ? handleRequestReset : handleConfirmReset}>
                <div className="mb-3 text-center">
                  <MangaLogo variant="light" height={34} />
                </div>

                <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-white/10 text-[#D9A441] text-[10px] font-semibold uppercase tracking-wider mb-2 border border-white/10">
                  <i className="fas fa-key text-[10px]"></i>
                  <span>Credential Recovery</span>
                </div>

                <h2 className="text-xl font-extrabold text-white tracking-tight mb-1 font-serif">
                  Reset Admin Password
                </h2>
                <p className="text-xs text-white/60 mb-4 max-w-xs">
                  {resetStep === 'request'
                    ? 'Request a single-use expiring reset token for your administrator account.'
                    : 'Enter your reset token and set a new master password.'}
                </p>

                {resetError && (
                  <div className="w-full p-2.5 mb-3 rounded-xl bg-rose-500/10 border border-rose-500/30 text-rose-300 text-xs text-left flex items-center gap-2">
                    <i className="fas fa-circle-exclamation text-rose-400 flex-shrink-0"></i>
                    <span>{resetError}</span>
                  </div>
                )}

                {resetSuccess && (
                  <div className="w-full p-2.5 mb-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-xs text-left flex items-center gap-2">
                    <i className="fas fa-circle-check text-emerald-400 flex-shrink-0"></i>
                    <span>{resetSuccess}</span>
                  </div>
                )}

                <AnimatePresence mode="wait" initial={false}>
                  {resetStep === 'request' ? (
                    <motion.div
                      key="admin-reset-request"
                      className="w-full"
                      initial={shouldReduceMotion ? { opacity: 0 } : { opacity: 0, x: -12 }}
                      animate={{ opacity: 1, x: 0 }}
                      exit={shouldReduceMotion ? { opacity: 0 } : { opacity: 0, x: 12 }}
                      transition={stepTransition}
                    >
                      <div className="auth-input-group">
                        <label className="block text-[11px] font-semibold text-white/75 mb-1">
                          Administrator Email
                        </label>
                        <input
                          type="email"
                          required
                          className="auth-input font-mono"
                          placeholder="admin@manga.ng"
                          value={resetEmail}
                          onChange={(e) => setResetEmail(e.target.value)}
                        />
                      </div>

                      <button type="submit" disabled={resetLoading} className="auth-submit-btn">
                        {resetLoading ? 'Dispatching Token...' : 'Send Reset Token & Link →'}
                      </button>

                      <div className="w-full flex items-center justify-between text-[11px] mt-4">
                        <button
                          type="button"
                          onClick={openSignInPanel}
                          className="text-white/60 hover:text-white bg-transparent border-0 cursor-pointer p-0"
                        >
                          ← Back to Sign In
                        </button>
                        <button
                          type="button"
                          onClick={() => {
                            setResetError(null);
                            setResetStep('confirm');
                          }}
                          className="text-[#D9A441] font-semibold hover:underline bg-transparent border-0 cursor-pointer p-0"
                        >
                          Already have a token?
                        </button>
                      </div>
                    </motion.div>
                  ) : (
                    <motion.div
                      key="admin-reset-confirm"
                      className="w-full"
                      initial={shouldReduceMotion ? { opacity: 0 } : { opacity: 0, x: 12 }}
                      animate={{ opacity: 1, x: 0 }}
                      exit={shouldReduceMotion ? { opacity: 0 } : { opacity: 0, x: -12 }}
                      transition={stepTransition}
                    >
                      <div className="auth-input-group">
                        <input
                          type="email"
                          required
                          className="auth-input font-mono text-xs"
                          placeholder="Administrator Email"
                          value={resetEmail}
                          onChange={(e) => setResetEmail(e.target.value)}
                        />
                      </div>

                      <div className="auth-input-group">
                        <input
                          type="text"
                          required
                          className="auth-input font-mono text-xs"
                          placeholder="Paste Single-Use Reset Token"
                          value={resetToken}
                          onChange={(e) => setResetToken(e.target.value)}
                        />
                      </div>

                      <div className="auth-input-group relative">
                        <input
                          type={showNewPassword ? 'text' : 'password'}
                          required
                          className="auth-input font-mono pr-10"
                          placeholder="New Master Password (8+ chars, letters & numbers)"
                          value={newPassword}
                          onChange={(e) => setNewPassword(e.target.value)}
                        />
                        <button
                          type="button"
                          onClick={() => setShowNewPassword(!showNewPassword)}
                          className="absolute right-3 top-1/2 -translate-y-1/2 text-white/40 hover:text-white bg-transparent border-0 cursor-pointer text-xs p-1"
                          aria-label={showNewPassword ? 'Hide password' : 'Show password'}
                        >
                          <i className={`fas ${showNewPassword ? 'fa-eye-slash' : 'fa-eye'}`}></i>
                        </button>
                      </div>

                      <div className="auth-input-group">
                        <input
                          type={showNewPassword ? 'text' : 'password'}
                          required
                          className="auth-input font-mono"
                          placeholder="Confirm New Master Password"
                          value={confirmPassword}
                          onChange={(e) => setConfirmPassword(e.target.value)}
                        />
                      </div>

                      <button type="submit" disabled={resetLoading} className="auth-submit-btn">
                        {resetLoading ? 'Updating Password...' : 'Update Master Password →'}
                      </button>

                      <div className="w-full flex items-center justify-between text-[11px] mt-3">
                        <button
                          type="button"
                          onClick={() => {
                            setResetError(null);
                            setResetSuccess(null);
                            setResetStep('request');
                          }}
                          className="text-white/60 hover:text-white bg-transparent border-0 cursor-pointer p-0"
                        >
                          ← Resend Token
                        </button>
                        <button
                          type="button"
                          onClick={openSignInPanel}
                          className="text-[#D9A441] font-semibold hover:underline bg-transparent border-0 cursor-pointer p-0"
                        >
                          Return to Sign In
                        </button>
                      </div>
                    </motion.div>
                  )}
                </AnimatePresence>
              </form>
            </div>

            {/* =========================================================
                PANEL 2 (LEFT DEFAULT): ADMIN SIGN IN
                ========================================================= */}
            <div className="auth-form-container auth-sign-in">
              <form onSubmit={handleSubmit}>
                <div className="mb-3 text-center">
                  <MangaLogo variant="light" height={34} />
                </div>

                <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-white/10 text-[#D9A441] text-[10px] font-semibold uppercase tracking-wider mb-2 border border-white/10">
                  <i className="fas fa-shield-halved text-[10px]"></i>
                  <span>Restricted Operations Area</span>
                </div>

                <h1 className="text-xl font-extrabold text-white tracking-tight mb-1 font-serif">
                  Platform Operations Gate
                </h1>
                <p className="text-xs text-white/60 mb-4 max-w-xs">
                  Enter authorized administrator credentials to manage database state, microservices, and telemetry.
                </p>

                {error && (
                  <div className="w-full mb-3 p-2.5 rounded-xl bg-rose-500/10 border border-rose-500/30 text-rose-300 text-xs text-left flex items-center gap-2">
                    <i className="fas fa-circle-exclamation text-rose-400 flex-shrink-0"></i>
                    <span>{error}</span>
                  </div>
                )}

                {signInNotice && (
                  <div className="w-full mb-3 p-2.5 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-xs text-left flex items-center gap-2">
                    <i className="fas fa-circle-check text-emerald-400 flex-shrink-0"></i>
                    <span>{signInNotice}</span>
                  </div>
                )}

                <div className="auth-input-group">
                  <label className="block text-[11px] font-semibold text-white/75 mb-1">
                    Administrator Email
                  </label>
                  <input
                    type="email"
                    required
                    value={email}
                    onChange={(e) => setEmail(e.target.value)}
                    placeholder="admin@manga.ng"
                    className="auth-input font-mono"
                  />
                </div>

                <div className="auth-input-group">
                  <label className="block text-[11px] font-semibold text-white/75 mb-1">
                    Master Password
                  </label>
                  <div className="relative">
                    <input
                      type={showPassword ? 'text' : 'password'}
                      required
                      value={password}
                      onChange={(e) => setPassword(e.target.value)}
                      placeholder="••••••••••••"
                      className="auth-input font-mono pr-10"
                    />
                    <button
                      type="button"
                      onClick={() => setShowPassword(!showPassword)}
                      className="absolute right-3 top-1/2 -translate-y-1/2 text-white/40 hover:text-white bg-transparent border-0 cursor-pointer text-xs p-1"
                      aria-label={showPassword ? 'Hide password' : 'Show password'}
                    >
                      <i className={`fas ${showPassword ? 'fa-eye-slash' : 'fa-eye'}`}></i>
                    </button>
                  </div>
                </div>

                <div className="w-full flex justify-end items-center text-xs mt-1 mb-1">
                  <button
                    type="button"
                    onClick={openResetPanel}
                    className="text-[#D9A441] hover:underline font-semibold text-[11px] bg-transparent border-0 cursor-pointer p-0"
                  >
                    Forgot / Reset Password?
                  </button>
                </div>

                <button type="submit" disabled={loading} className="auth-submit-btn flex items-center justify-center gap-2">
                  <i className="fas fa-key text-[#D9A441]"></i>
                  <span>{loading ? 'Authenticating Operator...' : 'Authenticate Administrator Access →'}</span>
                </button>
              </form>
            </div>

            {/* =========================================================
                SLIDING TOGGLE CONTAINER (CLAY GRADIENT OVERLAY)
                ========================================================= */}
            <div className="auth-toggle-container">
              <div className="auth-toggle">
                {/* Left Overlay Panel (Visible when Reset Password is active) */}
                <div className="auth-toggle-panel auth-toggle-left">
                  <div className="mb-4">
                    <MangaLogo variant="light" height={36} />
                  </div>
                  <h1>Operations Gate</h1>
                  <p>
                    Have your master password ready? Slide back to authenticate your administrator session.
                  </p>
                  <button type="button" className="ghost-btn" onClick={openSignInPanel}>
                    Back to Sign In
                  </button>
                </div>

                {/* Right Overlay Panel (Visible by default on Sign In) */}
                <div className="auth-toggle-panel auth-toggle-right">
                  <div className="mb-4">
                    <MangaLogo variant="light" height={36} />
                  </div>
                  <h1>Key Recovery</h1>
                  <p>
                    Locked out or rotating your master key? Request a single-use reset token to restore administrator access.
                  </p>
                  <button type="button" className="ghost-btn" onClick={openResetPanel}>
                    Reset Password
                  </button>
                </div>
              </div>
            </div>
          </div>

          <div className="mt-6 text-center space-y-2">
            <Link
              href="/"
              className="text-xs text-white/60 hover:text-white no-underline transition-colors inline-flex items-center gap-1.5"
            >
              <i className="fas fa-arrow-left text-[10px]"></i>
              <span>Return to Manga Storefront</span>
            </Link>
            <p className="text-[10px] text-white/30 font-mono">
              Unauthorized access attempts are monitored and logged.
            </p>
          </div>
        </div>
      </main>
    </div>
  );
}

export default function AdminLoginPage() {
  return (
    <Suspense
      fallback={
        <div className="min-h-screen flex items-center justify-center bg-[#161311] text-white">
          <div className="w-8 h-8 border-2 border-white/20 border-t-[#D9A441] rounded-full animate-spin"></div>
        </div>
      }
    >
      <AdminLoginContent />
    </Suspense>
  );
}
