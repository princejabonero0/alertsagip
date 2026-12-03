import { Link, useNavigate } from 'react-router-dom';
import { useApp } from '../context/AppContext';
import { api } from '../api';

export default function Shell({ children }) {
  const { user, setUser, language, setLanguage } = useApp();
  const navigate = useNavigate();

  const logout = async () => {
    try { await api('/api/auth/logout', { method: 'POST' }); } catch (_) {}
    setUser(null);
    navigate('/');
  };

  const dashboard = user?.role === 'dispatcher' ? '/dispatcher'
    : user?.role === 'responder' ? '/responder'
    : user?.role === 'admin' ? '/admin'
    : user?.role === 'resident' ? '/resident' : null;

  return (
    <div className="app-shell">
      <header className="topbar">
        <Link className="brand" to="/"><span className="brand-mark">SA</span><span>SagipAlert</span></Link>
        <nav aria-label="Primary">
          {dashboard && <Link to={dashboard}>Dashboard</Link>}
          {!user && <><Link to="/login">Log in</Link><Link to="/register">Register</Link></>}
          {user && <button className="link-button" onClick={logout}>Log out</button>}
          <button className="language-button" onClick={() => setLanguage(language === 'en' ? 'ceb' : 'en')} aria-label="Change language">
            {language === 'en' ? 'EN / CEB' : 'CEB / EN'}
          </button>
        </nav>
      </header>
      <main>{children}</main>
      <footer><strong>Digital support only.</strong> SagipAlert does not replace trained emergency responders or emergency hotlines. Location tracking depends on device GPS and signal. Record accuracy depends on user-provided information.</footer>
    </div>
  );
}
