import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { api } from '../api';
import { useApp } from '../context/AppContext';

export default function LoginPage() {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const { setUser } = useApp();
  const navigate = useNavigate();

  const submit = async event => {
    event.preventDefault(); setError('');
    try {
      const data = await api('/api/auth/login', { method: 'POST', body: { email, password } });
      setUser(data.user);
      const route = { dispatcher:'/dispatcher', responder:'/responder', admin:'/admin', resident:'/resident' }[data.user.role];
      navigate(route || '/');
    } catch (e) { setError(e.message); }
  };

  return (
    <section className="narrow-card">
      <h1>Sign in</h1>
      <form onSubmit={submit}>
        <label>
          Email
          <input type="email" value={email} onChange={e=>setEmail(e.target.value)} required />
        </label>
        <label>
          Password
          <input type="password" value={password} onChange={e=>setPassword(e.target.value)} required />
        </label>
        {error && <p className="error">{error}</p>}
        <button className="primary-button" type="submit">Sign in</button>
      </form>
      <div className="account-links">
        <a href="/register">Create resident account</a>
        <a href="/reset-password">Reset password</a>
      </div>
    </section>
  );
}
