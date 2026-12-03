import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { api } from '../api';
import IncidentMap from '../components/IncidentMap';
import { io } from 'socket.io-client';
import { useApp } from '../context/AppContext';
import { t } from '../i18n';

export default function TrackingPage() {
  const { token } = useParams();
  const { language } = useApp();
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [rating, setRating] = useState(5);
  const [comment, setComment] = useState('');
  const [feedbackResult, setFeedbackResult] = useState('');
  const [dispatcherPhone, setDispatcherPhone] = useState('09000000002');

  useEffect(() => {
    api('/api/track/' + token).then(setData).catch(e => setError(e.message));
    const interval = setInterval(() => {
      api('/api/track/' + token + '/live-location')
        .then(d => setData(v => v ? { ...v, live: d.location, tracking_active: d.tracking_active } : v))
        .catch(() => {});
    }, 5000);
    return () => clearInterval(interval);
  }, [token]);

  useEffect(() => {
    let socket = null;
    api('/api/track/' + token + '/live-location').then(live => {
      setData(v => v ? { ...v, live: live.location, tracking_active: live.tracking_active } : v);
      if (!live.room_token || !live.location?.incident_id) return;

      socket = io('http://127.0.0.1:9090', { transports: ['websocket', 'polling'] });
      socket.on('connect', () => socket.emit('tracking:join', {
        incidentId: live.location.incident_id,
        roomToken: live.room_token,
      }));
      socket.on('tracking:location', location => {
        setData(v => v ? { ...v, live: { ...v.live, last_lat: location.lat, last_lng: location.lng, last_location_at: location.recordedAt } } : v);
      });
      socket.on('tracking:status', status => {
        setData(v => v ? { ...v, incident: { ...v.incident, status: status.status }, tracking_active: status.status !== 'resolved' && status.status !== 'closed' } : v);
      });
    }).catch(() => {});

    return () => socket?.disconnect();
  }, [token]);

  useEffect(() => {
    api('/api/public/config').then(config => setDispatcherPhone(config.dispatcher_phone)).catch(() => {});
  }, []);

  const submitFeedback = async event => {
    event.preventDefault();
    setFeedbackResult('');
    try {
      await api('/api/track/' + token + '/feedback', { method: 'POST', body: { rating: Number(rating), comment } });
      setFeedbackResult('Thank you for your feedback.');
    } catch (feedbackError) {
      setFeedbackResult(feedbackError.message);
    }
  };

  if (error) return <section className="narrow-card"><h1>Tracking unavailable</h1><p className="error">{error}</p></section>;
  if (!data) return <p className="loading">Loading tracking details…</p>;

  const incident = data.incident;
  const responder = data.live || data.responder;
  const canFeedback = ['resolved', 'closed'].includes(incident.status);

  return (
    <section className="tracking-page">
      <div className="tracking-status">
        <p>{t(language, 'trackingCode')} <strong>{incident.code}</strong></p>
        <h1>{t(`incident.status.${incident.status}`)}</h1>
        {responder && <>
          <p>{responder.responder_name || responder.unit_name}</p>
          <p>{t(language, 'lastUpdated')}: {responder.last_location_at || '—'}</p>
        </>}
        <a className="primary-button" href={`tel:${dispatcherPhone}`}>{t(language, 'callDispatcher')}</a>
      </div>

      <IncidentMap
        incident={incident}
        responder={responder ? {
          lat: responder.last_lat,
          lng: responder.last_lng,
          status: responder.status || responder.responder_status
        } : null}
        height="65vh"
      />

      {canFeedback && (
        <section className="narrow-card feedback-card">
          <h2>{t(language, 'rateResponse')}</h2>
          <form onSubmit={submitFeedback}>
            <label>Rating
              <select value={rating} onChange={event => setRating(event.target.value)}>
                <option value="5">5 - Excellent</option>
                <option value="4">4 - Good</option>
                <option value="3">3 - Fair</option>
                <option value="2">2 - Poor</option>
                <option value="1">1 - Very poor</option>
              </select>
            </label>
            <label>{t(language, 'comment')}
              <textarea value={comment} onChange={event => setComment(event.target.value)} maxLength="1000" rows="3" />
            </label>
            <button className="primary-button" type="submit">{t(language, 'submitFeedback')}</button>
            {feedbackResult && <p>{feedbackResult}</p>}
          </form>
        </section>
      )}
    </section>
  );
}
