import { useState } from 'react';
import { api } from '../api';

export default function ResetPasswordPage() {
  const [step, setStep] = useState('request');
  const [email, setEmail] = useState('');
  const [token, setToken] = useState('');
  const [password, setPassword] = useState('');
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');

  const requestReset = async event => {
    event.preventDefault();
    setError(''); setMessage('');
    try {
      const data = await api('/api/auth/password-reset/request', { method: 'POST', body: { email } });
      setMessage(data.development_token
        ? 'Development reset token: ' + data.development_token
        : data.message);
      if (data.development_token) setToken(data.development_token);
      setStep('confirm');
    } catch (requestError) { setError(requestError.message); }
  };

  const confirmReset = async event => {
    event.preventDefault();
    setError(''); setMessage('');
    try {
      const data = await api('/api/auth/password-reset/confirm', { method: 'POST', body: { token, password } });
      setMessage(data.message || 'Password reset complete.');
      setStep('complete');
    } catch (confirmError) { setError(confirmError.message); }
  };

  if (step === 'complete') {
    return <section className="narrow-card"><h1>Password reset complete</h1><p className="success">{message}</p><a className="primary-button" href="/login">Sign in</a></section>;
  }

  return (
    <section className="narrow-card">
      <h1>Reset password</h1>
      {step === 'request' ? (
        <form onSubmit={requestReset}>
          <label>Email<input type="email" value={email} onChange={event => setEmail(event.target.value)} required /></label>
          {error && <p className="error">{error}</p>}
          {message && <p className="success">{message}</p>}
          <button className="primary-button" type="submit">Request reset</button>
        </form>
      ) : (
        <form onSubmit={confirmReset}>
          <label>Reset token<input value={token} onChange={event => setToken(event.target.value)} required /></label>
          <label>New password (12+ characters)<input type="password" value={password} onChange={event => setPassword(event.target.value)} minLength="12" required /></label>
          {error && <p className="error">{error}</p>}
          {message && <p className="success">{message}</p>}
          <button className="primary-button" type="submit">Set new password</button>
        </form>
      )}
    </section>
  );
}
