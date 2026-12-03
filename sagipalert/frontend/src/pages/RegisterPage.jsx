import { useState } from 'react';
import { api } from '../api';

export default function RegisterPage() {
  const [form, setForm] = useState({ full_name:'', email:'', phone:'', password:'', language:'en' });
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');
  const change = e => setForm({ ...form, [e.target.name]: e.target.value });
  const submit = async e => {
    e.preventDefault(); setError(''); setMessage('');
    try { await api('/api/auth/register', { method:'POST', body:form }); setMessage('Resident account created.'); } catch(e) { setError(e.message); }
  };
  return <section className="narrow-card"><h1>Resident registration</h1><form onSubmit={submit}><label>Name<input name="full_name" value={form.full_name} onChange={change} required /></label><label>Email<input name="email" type="email" value={form.email} onChange={change} required /></label><label>Mobile number<input name="phone" value={form.phone} onChange={change} required /></label><label>Password<input name="password" type="password" minLength="12" value={form.password} onChange={change} required /></label><label>Language<select name="language" value={form.language} onChange={change}><option value="en">English</option><option value="ceb">Cebuano</option></select></label>{error&&<p className="error">{error}</p>} {message&&<p className="success">{message}</p>}<button className="primary-button">Register</button></form></section>;
}
