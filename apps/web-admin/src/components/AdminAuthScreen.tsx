import * as React from 'react';
import {
  AlertCircle,
  Lock,
  ExternalLink,
  KeyRound,
  CheckCircle2,
  Eye,
  EyeOff,
} from 'lucide-react';
import { MangaLogo } from './MangaLogo.js';

interface AdminAuthScreenProps {
  loginEmail: string;
  setLoginEmail: (val: string) => void;
  loginPassword: string;
  setLoginPassword: (val: string) => void;
  authStep: 'credentials' | '2fa';
  setAuthStep: (val: 'credentials' | '2fa') => void;
  twoFaMethod: 'google_authenticator' | 'email';
  setTwoFaMethod: (val: 'google_authenticator' | 'email') => void;
  twoFaCode: string;
  setTwoFaCode: (val: string) => void;
  authError: string | null;
  authLoading: boolean;
  onSubmitLogin: (e: React.FormEvent) => void;
  onSubmit2fa: (e: React.FormEvent) => void;
  onRequestPasswordReset?: (email: string) => Promise<{ success: boolean; message: string; testResetCode?: string }>;
  onConfirmPasswordReset?: (email: string, code: string, newPassword: string) => Promise<{ success: boolean; message: string }>;
  totpSecret: string;
  testOtp: string | null;
  calculateTotpCode: (secret: string) => string;
  showToast: (text: string, type?: 'success' | 'info' | 'error') => void;
}

export const AdminAuthScreen: React.FC<AdminAuthScreenProps> = ({
  loginEmail,
  setLoginEmail,
  loginPassword,
  setLoginPassword,
  authStep,
  setAuthStep,
  twoFaMethod,
  setTwoFaMethod,
  twoFaCode,
  setTwoFaCode,
  authError,
  authLoading,
  onSubmitLogin,
  onSubmit2fa,
  onRequestPasswordReset,
  onConfirmPasswordReset,
  totpSecret,
  testOtp,
  calculateTotpCode,
  showToast,
}) => {
  const [isActive, setIsActive] = React.useState(false);
  const [rightPanelMode, setRightPanelMode] = React.useState<'reset' | 'clearance'>('reset');

  // Password Reset fields
  const [resetStep, setResetStep] = React.useState<'request' | 'confirm'>('request');
  const [resetEmail, setResetEmail] = React.useState(loginEmail || 'admin@manga.ng');
  const [resetCode, setResetCode] = React.useState('');
  const [issuedResetCode, setIssuedResetCode] = React.useState<string | null>(null);
  const [newPassword, setNewPassword] = React.useState('');
  const [confirmPassword, setConfirmPassword] = React.useState('');
  const [showNewPassword, setShowNewPassword] = React.useState(false);
  const [resetLoading, setResetLoading] = React.useState(false);
  const [resetError, setResetError] = React.useState<string | null>(null);
  const [resetSuccess, setResetSuccess] = React.useState<string | null>(null);
  const [signInNotice, setSignInNotice] = React.useState<string | null>(null);

  // Clearance Request fields
  const [reqName, setReqName] = React.useState('');
  const [reqEmail, setReqEmail] = React.useState('');
  const [reqDept, setReqDept] = React.useState('Escrow & Settlement Operations');
  const [reqPin, setReqPin] = React.useState('');

  const openResetPanel = () => {
    setResetError(null);
    setResetSuccess(null);
    if (loginEmail.trim()) {
      setResetEmail(loginEmail.trim());
    }
    setRightPanelMode('reset');
    setIsActive(true);
  };

  const openClearancePanel = () => {
    setRightPanelMode('clearance');
    setIsActive(true);
  };

  const openSignInPanel = () => {
    setResetError(null);
    setIsActive(false);
  };

  const handleRequestResetSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!resetEmail.trim()) {
      setResetError('Please enter your administrator email address.');
      return;
    }
    setResetError(null);
    setResetSuccess(null);
    setResetLoading(true);

    try {
      if (onRequestPasswordReset) {
        const res = await onRequestPasswordReset(resetEmail.trim());
        setIssuedResetCode(res.testResetCode || null);
        setResetSuccess(res.message);
      } else {
        setResetSuccess(`A 6-digit password reset code has been dispatched to ${resetEmail.trim()}.`);
      }
      setResetStep('confirm');
    } catch (err: any) {
      setResetError(err.message || 'Unable to send reset verification code.');
    } finally {
      setResetLoading(false);
    }
  };

  const handleConfirmResetSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!resetCode.trim() || !newPassword) {
      setResetError('Verification code and new password are required.');
      return;
    }
    if (newPassword !== confirmPassword) {
      setResetError('Passwords do not match.');
      return;
    }
    if (newPassword.length < 8 || !/[a-zA-Z]/.test(newPassword) || !/[0-9]/.test(newPassword)) {
      setResetError('Password must be at least 8 characters and include letters and numbers.');
      return;
    }

    setResetError(null);
    setResetSuccess(null);
    setResetLoading(true);

    try {
      if (onConfirmPasswordReset) {
        await onConfirmPasswordReset(resetEmail.trim(), resetCode.trim(), newPassword);
      }
      setLoginEmail(resetEmail.trim());
      setLoginPassword('');
      setAuthStep('credentials');
      setResetCode('');
      setIssuedResetCode(null);
      setNewPassword('');
      setConfirmPassword('');
      setResetStep('request');
      setSignInNotice('Master password updated. Sign in with your new credentials.');
      showToast('Administrator password updated successfully.', 'success');
      setIsActive(false);
    } catch (err: any) {
      setResetError(err.message || 'Invalid or expired password reset code.');
    } finally {
      setResetLoading(false);
    }
  };

  const handleClearanceSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!reqEmail) return;

    setLoginEmail(reqEmail);
    showToast(`Clearance request submitted for ${reqName || reqEmail}. Pending Lead Approval.`, 'success');
    setIsActive(false);
  };

  const fillDemoAdmin = () => {
    setLoginEmail('admin@manga.ng');
    setLoginPassword('AdminPass123!');
    showToast('Demo administrator credentials filled.', 'info');
  };

  return (
    <div className="auth-page-wrapper">
      <div className={`auth-container ${isActive ? 'active' : ''}`} id="adminAuthContainer">
        
        {/* =========================================================
            PANEL 1: PASSWORD RESET OR CLEARANCE REQUEST (SLIDES RIGHT)
            ========================================================= */}
        <div className="auth-form-container auth-sign-up">
          {rightPanelMode === 'reset' ? (
            <form onSubmit={resetStep === 'request' ? handleRequestResetSubmit : handleConfirmResetSubmit}>
              <div
                className="squircle"
                style={{
                  width: '44px',
                  height: '44px',
                  backgroundColor: 'var(--accent-primary-glow)',
                  color: 'var(--accent-primary)',
                  marginBottom: '10px',
                }}
              >
                <KeyRound size={20} />
              </div>

              <h2
                style={{
                  fontFamily: 'Fraunces, Georgia, serif',
                  fontSize: '20px',
                  fontWeight: 800,
                  margin: '0 0 2px',
                  color: 'var(--text-primary)',
                  letterSpacing: '-0.02em',
                }}
              >
                Reset Admin Password
              </h2>

              <p style={{ margin: '0 0 12px', fontSize: '12px', color: 'var(--text-muted)' }}>
                {resetStep === 'request'
                  ? 'Request a 6-digit single-use security reset code'
                  : 'Verify your reset code and set a new master password'}
              </p>

              {resetError && (
                <div
                  className="status-pill bad"
                  style={{
                    width: '100%',
                    padding: '8px 12px',
                    borderRadius: '8px',
                    fontSize: '11.5px',
                    marginBottom: '10px',
                    textAlign: 'left',
                  }}
                >
                  <AlertCircle size={13} />
                  <span>{resetError}</span>
                </div>
              )}

              {resetSuccess && (
                <div
                  className="status-pill good"
                  style={{
                    width: '100%',
                    padding: '8px 12px',
                    borderRadius: '8px',
                    fontSize: '11.5px',
                    marginBottom: '10px',
                    textAlign: 'left',
                  }}
                >
                  <CheckCircle2 size={13} />
                  <span>{resetSuccess}</span>
                </div>
              )}

              {resetStep === 'request' ? (
                <div key="reset-step-request" className="auth-step-panel">
                  <div className="auth-input-group">
                    <input
                      type="email"
                      required
                      className="auth-input"
                      placeholder="Officer Email (admin@manga.ng)"
                      value={resetEmail}
                      onChange={(e) => setResetEmail(e.target.value)}
                    />
                  </div>

                  <button type="submit" disabled={resetLoading} className="auth-submit-btn">
                    {resetLoading ? 'Dispatching Reset Code...' : 'Send Reset Code →'}
                  </button>

                  <div
                    style={{
                      width: '100%',
                      display: 'flex',
                      justifyContent: 'space-between',
                      alignItems: 'center',
                      fontSize: '11.5px',
                      marginTop: '14px',
                    }}
                  >
                    <button
                      type="button"
                      onClick={openSignInPanel}
                      style={{
                        background: 'none',
                        border: 'none',
                        color: 'var(--text-muted)',
                        cursor: 'pointer',
                        fontSize: '11.5px',
                        padding: 0,
                      }}
                    >
                      ← Back to Sign In
                    </button>
                    <button
                      type="button"
                      onClick={() => {
                        setResetError(null);
                        setResetStep('confirm');
                      }}
                      style={{
                        background: 'none',
                        border: 'none',
                        color: 'var(--accent-primary)',
                        fontWeight: 700,
                        cursor: 'pointer',
                        fontSize: '11.5px',
                        padding: 0,
                      }}
                    >
                      Already have a code?
                    </button>
                  </div>
                </div>
              ) : (
                <div key="reset-step-confirm" className="auth-step-panel">
                  <div className="auth-input-group">
                    <input
                      type="text"
                      required
                      maxLength={6}
                      className="auth-input"
                      style={{
                        fontSize: '18px',
                        textAlign: 'center',
                        letterSpacing: '6px',
                        fontFamily: 'JetBrains Mono, monospace',
                      }}
                      placeholder="000000"
                      value={resetCode}
                      onChange={(e) => setResetCode(e.target.value.replace(/\D/g, ''))}
                    />
                  </div>

                  {issuedResetCode && (
                    <div
                      style={{
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'space-between',
                        width: '100%',
                        padding: '7px 12px',
                        backgroundColor: 'var(--bg-well)',
                        borderRadius: '8px',
                        fontSize: '11px',
                        marginBottom: '10px',
                      }}
                    >
                      <span style={{ color: 'var(--text-muted)' }}>
                        Reset Code: <strong style={{ color: 'var(--accent-gold)' }}>{issuedResetCode}</strong>
                      </span>
                      <button
                        type="button"
                        onClick={() => setResetCode(issuedResetCode)}
                        style={{
                          background: 'none',
                          border: 'none',
                          color: 'var(--accent-primary)',
                          fontWeight: 700,
                          cursor: 'pointer',
                          fontSize: '11px',
                        }}
                      >
                        (Autofill)
                      </button>
                    </div>
                  )}

                  <div className="auth-input-group" style={{ position: 'relative' }}>
                    <input
                      type={showNewPassword ? 'text' : 'password'}
                      required
                      className="auth-input"
                      style={{ paddingRight: '36px' }}
                      placeholder="New Master Password (8+ chars, letters & numbers)"
                      value={newPassword}
                      onChange={(e) => setNewPassword(e.target.value)}
                    />
                    <button
                      type="button"
                      onClick={() => setShowNewPassword(!showNewPassword)}
                      aria-label={showNewPassword ? 'Hide password' : 'Show password'}
                      style={{
                        position: 'absolute',
                        right: '10px',
                        top: '50%',
                        transform: 'translateY(-50%)',
                        background: 'none',
                        border: 'none',
                        color: 'var(--text-muted)',
                        cursor: 'pointer',
                        display: 'flex',
                        padding: '2px',
                      }}
                    >
                      {showNewPassword ? <EyeOff size={14} /> : <Eye size={14} />}
                    </button>
                  </div>

                  <div className="auth-input-group">
                    <input
                      type={showNewPassword ? 'text' : 'password'}
                      required
                      className="auth-input"
                      placeholder="Confirm New Master Password"
                      value={confirmPassword}
                      onChange={(e) => setConfirmPassword(e.target.value)}
                    />
                  </div>

                  <button type="submit" disabled={resetLoading} className="auth-submit-btn">
                    {resetLoading ? 'Updating Password...' : 'Update Master Password →'}
                  </button>

                  <div
                    style={{
                      width: '100%',
                      display: 'flex',
                      justifyContent: 'space-between',
                      alignItems: 'center',
                      fontSize: '11.5px',
                      marginTop: '12px',
                    }}
                  >
                    <button
                      type="button"
                      onClick={() => {
                        setResetError(null);
                        setResetSuccess(null);
                        setResetStep('request');
                      }}
                      style={{
                        background: 'none',
                        border: 'none',
                        color: 'var(--text-muted)',
                        cursor: 'pointer',
                        fontSize: '11.5px',
                        padding: 0,
                      }}
                    >
                      ← Resend Code
                    </button>
                    <button
                      type="button"
                      onClick={openSignInPanel}
                      style={{
                        background: 'none',
                        border: 'none',
                        color: 'var(--accent-primary)',
                        fontWeight: 700,
                        cursor: 'pointer',
                        fontSize: '11.5px',
                        padding: 0,
                      }}
                    >
                      Return to Sign In
                    </button>
                  </div>
                </div>
              )}
            </form>
          ) : (
            <form onSubmit={handleClearanceSubmit}>
              <div style={{ marginBottom: '12px', textAlign: 'center' }}>
                <MangaLogo height={34} />
              </div>

              <h2
                style={{
                  fontFamily: 'Fraunces, Georgia, serif',
                  fontSize: '20px',
                  fontWeight: 800,
                  margin: '0 0 2px',
                  color: 'var(--text-primary)',
                  letterSpacing: '-0.02em',
                }}
              >
                Request Clearance
              </h2>

              <p style={{ margin: '0 0 10px', fontSize: '12px', color: 'var(--text-muted)' }}>
                Manga Marketsquare Operations Clearance Registry
              </p>

              <div className="auth-social-icons">
                <button
                  type="button"
                  className="auth-social-btn"
                  title="Single Sign-On with Google Workspace"
                  onClick={() => {
                    setReqEmail('ops@manga.ng');
                    setReqName('Manga Operations Officer');
                    showToast('Google Workspace enterprise identity verified.', 'info');
                  }}
                >
                  <svg width="18" height="18" viewBox="0 0 24 24">
                    <path
                      fill="currentColor"
                      d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"
                    />
                    <path
                      fill="currentColor"
                      d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"
                    />
                    <path
                      fill="currentColor"
                      d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.06H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.94l2.85-2.22.81-.63z"
                    />
                    <path
                      fill="currentColor"
                      d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.06l3.66 2.84c.87-2.6 3.3-4.52 6.16-4.52z"
                    />
                  </svg>
                </button>
                <button
                  type="button"
                  className="auth-social-btn"
                  title="Sign in with Microsoft Entra ID"
                  onClick={() => showToast('Microsoft Entra ID token checked.', 'info')}
                >
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
                    <path d="M1 1h10v10H1zM13 1h10v10H13zM1 13h10v10H1zM13 13h10v10H13z"/>
                  </svg>
                </button>
              </div>

              <span style={{ fontSize: '11px', color: 'var(--text-muted)', marginBottom: '8px' }}>
                or submit officer accreditation credentials
              </span>

              <div className="auth-input-group">
                <input
                  type="text"
                  required
                  className="auth-input"
                  placeholder="Staff Officer Full Name"
                  value={reqName}
                  onChange={(e) => setReqName(e.target.value)}
                />
              </div>

              <div className="auth-input-group">
                <input
                  type="email"
                  required
                  className="auth-input"
                  placeholder="Officer Email (e.g. officer@manga.ng)"
                  value={reqEmail}
                  onChange={(e) => setReqEmail(e.target.value)}
                />
              </div>

              <div className="auth-input-group">
                <select
                  className="auth-input"
                  value={reqDept}
                  onChange={(e) => setReqDept(e.target.value)}
                  style={{ cursor: 'pointer' }}
                >
                  <option value="Escrow & Settlement Operations">Escrow & Settlement Operations</option>
                  <option value="Marketplace Dispute Resolution">Marketplace Dispute Resolution</option>
                  <option value="Vendor Verification & Compliance">Vendor Verification & CAC Audit</option>
                  <option value="Logistics Dispatch Coordination">Logistics & Hub Coordination</option>
                  <option value="Core Platform Engineering">Core Platform Engineering</option>
                </select>
              </div>

              <div className="auth-input-group">
                <input
                  type="password"
                  required
                  className="auth-input"
                  placeholder="Department Security PIN / Clearance Key"
                  value={reqPin}
                  onChange={(e) => setReqPin(e.target.value)}
                />
              </div>

              <button type="submit" className="auth-submit-btn">
                Submit Clearance Application
              </button>
            </form>
          )}
        </div>

        {/* =========================================================
            PANEL 2: SIGN IN (OPERATIONS CONSOLE)
            ========================================================= */}
        <div className="auth-form-container auth-sign-in">
          {authStep === 'credentials' ? (
            <form onSubmit={onSubmitLogin}>
              <div style={{ marginBottom: '12px', textAlign: 'center' }}>
                <MangaLogo height={34} />
              </div>

              <h2
                style={{
                  fontFamily: 'Fraunces, Georgia, serif',
                  fontSize: '20px',
                  fontWeight: 800,
                  margin: '0 0 2px',
                  color: 'var(--text-primary)',
                  letterSpacing: '-0.02em',
                }}
              >
                Admin Sign In
              </h2>

              <p style={{ margin: '0 0 10px', fontSize: '12px', color: 'var(--text-muted)' }}>
                Level 2 RBAC &bull; Providus Escrow & Dispute Governance
              </p>

              {/* Social Login Icons */}
              <div className="auth-social-icons">
                <button
                  type="button"
                  className="auth-social-btn"
                  title="Sign in with Google Workspace"
                  onClick={fillDemoAdmin}
                >
                  <svg width="18" height="18" viewBox="0 0 24 24">
                    <path
                      fill="currentColor"
                      d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"
                    />
                    <path
                      fill="currentColor"
                      d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"
                    />
                    <path
                      fill="currentColor"
                      d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.06H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.94l2.85-2.22.81-.63z"
                    />
                    <path
                      fill="currentColor"
                      d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.06l3.66 2.84c.87-2.6 3.3-4.52 6.16-4.52z"
                    />
                  </svg>
                </button>
                <button
                  type="button"
                  className="auth-social-btn"
                  title="Sign in with Microsoft Entra ID"
                  onClick={fillDemoAdmin}
                >
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
                    <path d="M1 1h10v10H1zM13 1h10v10H13zM1 13h10v10H1zM13 13h10v10H13z"/>
                  </svg>
                </button>
              </div>

              <span style={{ fontSize: '11px', color: 'var(--text-muted)', marginBottom: '8px' }}>
                or authenticate with admin credentials
              </span>

              {authError && (
                <div
                  className="status-pill bad"
                  style={{
                    width: '100%',
                    padding: '8px 12px',
                    borderRadius: '8px',
                    fontSize: '11.5px',
                    marginBottom: '10px',
                    textAlign: 'left',
                  }}
                >
                  <AlertCircle size={13} />
                  <span>{authError}</span>
                </div>
              )}

              {signInNotice && (
                <div
                  className="status-pill good"
                  style={{
                    width: '100%',
                    padding: '8px 12px',
                    borderRadius: '8px',
                    fontSize: '11.5px',
                    marginBottom: '10px',
                    textAlign: 'left',
                  }}
                >
                  <CheckCircle2 size={13} />
                  <span>{signInNotice}</span>
                </div>
              )}

              <div className="auth-input-group">
                <input
                  type="email"
                  required
                  className="auth-input"
                  placeholder="Officer Email (admin@manga.ng)"
                  value={loginEmail}
                  onChange={(e) => setLoginEmail(e.target.value)}
                />
              </div>

              <div className="auth-input-group">
                <input
                  type="password"
                  required
                  className="auth-input"
                  placeholder="Master Password"
                  value={loginPassword}
                  onChange={(e) => setLoginPassword(e.target.value)}
                />
              </div>

              <div
                style={{
                  width: '100%',
                  display: 'flex',
                  justifyContent: 'space-between',
                  alignItems: 'center',
                  fontSize: '11.5px',
                  margin: '4px 0 8px',
                }}
              >
                <button
                  type="button"
                  onClick={fillDemoAdmin}
                  style={{
                    background: 'none',
                    border: 'none',
                    color: 'var(--accent-gold)',
                    fontWeight: 700,
                    cursor: 'pointer',
                    fontSize: '11px',
                    padding: 0,
                  }}
                >
                  Demo: Lead Administrator
                </button>

                <button
                  type="button"
                  onClick={openResetPanel}
                  style={{
                    background: 'none',
                    border: 'none',
                    color: 'var(--accent-primary)',
                    fontWeight: 700,
                    cursor: 'pointer',
                    fontSize: '11.5px',
                    padding: 0,
                  }}
                >
                  Reset Password?
                </button>
              </div>

              <button type="submit" disabled={authLoading} className="auth-submit-btn">
                {authLoading ? 'Verifying...' : 'Proceed to Security 2FA →'}
              </button>
            </form>
          ) : (
            /* 2FA Verification Panel */
            <form onSubmit={onSubmit2fa}>
              <div
                className="squircle"
                style={{
                  width: '44px',
                  height: '44px',
                  backgroundColor: 'var(--accent-primary-glow)',
                  color: 'var(--accent-primary)',
                  marginBottom: '10px',
                }}
              >
                <Lock size={20} />
              </div>

              <h2
                style={{
                  fontFamily: 'Fraunces, Georgia, serif',
                  fontSize: '20px',
                  fontWeight: 800,
                  margin: '0 0 4px',
                  color: 'var(--text-primary)',
                }}
              >
                Officer 2FA Challenge
              </h2>
              <p style={{ margin: '0 0 16px', fontSize: '11.5px', color: 'var(--text-muted)' }}>
                Hardware TOTP or backup email verification code
              </p>

              {/* Method tabs */}
              <div className="tab-pill-group" style={{ marginBottom: '14px', width: '100%' }}>
                <button
                  type="button"
                  className={`tab-pill ${twoFaMethod === 'google_authenticator' ? 'active' : ''}`}
                  onClick={() => setTwoFaMethod('google_authenticator')}
                  style={{ flex: 1 }}
                >
                  Authenticator TOTP
                </button>
                <button
                  type="button"
                  className={`tab-pill ${twoFaMethod === 'email' ? 'active' : ''}`}
                  onClick={() => setTwoFaMethod('email')}
                  style={{ flex: 1 }}
                >
                  Email Token
                </button>
              </div>

              <div className="auth-input-group">
                <input
                  type="text"
                  required
                  maxLength={6}
                  className="auth-input"
                  style={{
                    fontSize: '22px',
                    textAlign: 'center',
                    letterSpacing: '8px',
                    fontFamily: 'JetBrains Mono, monospace',
                  }}
                  placeholder="000000"
                  value={twoFaCode}
                  onChange={(e) => setTwoFaCode(e.target.value.replace(/\D/g, ''))}
                />
              </div>

              <div
                style={{
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'space-between',
                  width: '100%',
                  padding: '8px 12px',
                  backgroundColor: 'var(--bg-well)',
                  borderRadius: '8px',
                  fontSize: '11px',
                  marginBottom: '14px',
                }}
              >
                <span style={{ color: 'var(--text-muted)' }}>
                  Code:{' '}
                  <strong style={{ color: 'var(--accent-gold)' }}>
                    {twoFaMethod === 'google_authenticator'
                      ? calculateTotpCode(totpSecret)
                      : testOtp || '882194'}
                  </strong>
                </span>
                <button
                  type="button"
                  onClick={() => {
                    const code =
                      twoFaMethod === 'google_authenticator'
                        ? calculateTotpCode(totpSecret)
                        : testOtp || '882194';
                    setTwoFaCode(code);
                  }}
                  style={{
                    background: 'none',
                    border: 'none',
                    color: 'var(--accent-primary)',
                    fontWeight: 700,
                    cursor: 'pointer',
                    fontSize: '11px',
                  }}
                >
                  (Autofill)
                </button>
              </div>

              <div style={{ display: 'flex', gap: '8px', width: '100%' }}>
                <button
                  type="button"
                  className="btn btn-secondary"
                  onClick={() => setAuthStep('credentials')}
                  style={{ flex: 1 }}
                >
                  ← Back
                </button>
                <button
                  type="submit"
                  disabled={authLoading || twoFaCode.length !== 6}
                  className="btn btn-primary"
                  style={{ flex: 2 }}
                >
                  {authLoading ? 'Verifying...' : 'Authenticate'}
                </button>
              </div>
            </form>
          )}
        </div>

        {/* =========================================================
            SLIDING TOGGLE CONTAINER (CLAY GRADIENT OVERLAY)
            ========================================================= */}
        <div className="auth-toggle-container">
          <div className="auth-toggle">
            {/* Left Overlay Panel (Shown when Reset Password or Request Clearance is active) */}
            <div className="auth-toggle-panel auth-toggle-left">
              <div style={{ marginBottom: '16px' }}>
                <MangaLogo variant="light" height={36} />
              </div>
              {rightPanelMode === 'reset' ? (
                <>
                  <h1>Key Recovery</h1>
                  <p>
                    Remembered your master password? Slide back to the operations console to authenticate with 2FA.
                  </p>
                  <button
                    type="button"
                    className="ghost-btn"
                    onClick={openSignInPanel}
                  >
                    Back to Sign In
                  </button>
                </>
              ) : (
                <>
                  <h1>Command Console</h1>
                  <p>
                    Already have active Level 2 security clearance? Sign in to monitor platform ledger and fulfill orders.
                  </p>
                  <button
                    type="button"
                    className="ghost-btn"
                    onClick={openSignInPanel}
                  >
                    Sign In
                  </button>
                </>
              )}
            </div>

            {/* Right Overlay Panel (Shown by default when Sign In is active) */}
            <div className="auth-toggle-panel auth-toggle-right">
              <div style={{ marginBottom: '16px' }}>
                <MangaLogo variant="light" height={36} />
              </div>
              <h1>Staff Clearance</h1>
              <p>
                New marketplace compliance officer or escrow auditor? Request credentials, or reset a lost password.
              </p>
              <div style={{ display: 'flex', gap: '10px', flexWrap: 'wrap', justifyContent: 'center' }}>
                <button
                  type="button"
                  className="ghost-btn"
                  onClick={openClearancePanel}
                >
                  Request Access
                </button>
                <button
                  type="button"
                  className="ghost-btn"
                  onClick={openResetPanel}
                >
                  Reset Password
                </button>
              </div>
            </div>
          </div>
        </div>

      </div>

      {/* Return to Customer Storefront Link */}
      <div style={{ marginTop: '20px', textAlign: 'center', fontSize: '12px' }}>
        <a
          href="http://localhost:3000"
          style={{
            color: 'var(--text-muted)',
            textDecoration: 'none',
            display: 'inline-flex',
            alignItems: 'center',
            gap: '6px',
            transition: 'color 0.2s ease',
          }}
          onMouseEnter={(e) => (e.currentTarget.style.color = 'var(--accent-primary)')}
          onMouseLeave={(e) => (e.currentTarget.style.color = 'var(--text-muted)')}
        >
          <span>← Return to Manga Customer Storefront</span>
          <ExternalLink size={12} />
        </a>
      </div>
    </div>
  );
};
