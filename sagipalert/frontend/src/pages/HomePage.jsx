import { useNavigate } from 'react-router-dom';
import { useApp } from '../context/AppContext';
import { t } from '../i18n';

export default function HomePage() {
  const navigate = useNavigate();
  const { language } = useApp();
  return (
    <div className="home">
      <section className="hero">
        <p className="eyebrow">Minglanilla, Cebu</p>
        <h1>Emergency help starts here.</h1>
        <p>Report an incident quickly or sign in to view your emergency history.</p>
        <button className="panic-button" onClick={() => navigate('/report')}>{t(language, 'reportEmergency')}</button>
      </section>
      <section className="quick-grid">
        <article><h2>Fast reporting</h2><p>Use GPS, a map pin, or a manual address.</p></article>
        <article><h2>Live updates</h2><p>Follow verified responders with a private tracking link.</p></article>
        <article><h2>Local coordination</h2><p>Authorized teams coordinate through SagipAlert.</p></article>
      </section>
    </div>
  );
}
