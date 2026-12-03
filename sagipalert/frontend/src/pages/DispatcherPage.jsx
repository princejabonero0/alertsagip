import { useEffect, useState } from 'react';
import { api } from '../api';
import PriorityBadge from '../components/PriorityBadge';
import IncidentMap from '../components/IncidentMap';

export default function DispatcherPage() {
  const [incidents, setIncidents] = useState([]);
  const [responders, setResponders] = useState([]);
  const [suggestions, setSuggestions] = useState([]);
  const [alerts, setAlerts] = useState([]);
  const [selectedId, setSelectedId] = useState(null);
  const [priority, setPriority] = useState('medium');
  const [severity, setSeverity] = useState('moderate');
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');

  const load = () => {
    api('/api/dispatcher/incidents').then(data => {
      setIncidents(data.incidents);
      if (!selectedId && data.incidents.length) setSelectedId(data.incidents[0].id);
    }).catch(loadError => setError(loadError.message));
    api('/api/dispatcher/responders/availability').then(data => setResponders(data.responders)).catch(() => {});
    api('/api/dispatcher/alerts').then(data => setAlerts(data.alerts)).catch(() => {});
  };

  useEffect(() => {
    load();
    const timer = setInterval(load, 10000);
    return () => clearInterval(timer);
  }, []);

  useEffect(() => {
    if (!selectedId) return;
    api('/api/dispatcher/incidents/' + selectedId + '/suggestions')
      .then(data => setSuggestions(data.suggestions))
      .catch(() => setSuggestions([]));
  }, [selectedId]);

  const selected = incidents.find(item => item.id === selectedId);

  const verify = async verification => {
    setError(''); setMessage('');
    try {
      await api('/api/dispatcher/incidents/' + selectedId + '/verification', {
        method: 'PUT',
        body: { verification, priority, severity, reason: verification === 'rejected' ? 'Rejected by dispatcher after review' : 'Dispatcher assessment completed' }
      });
      setMessage('Incident verification updated.');
      load();
    } catch (verifyError) { setError(verifyError.message); }
  };

  const assign = async responderId => {
    setError(''); setMessage('');
    try {
      await api('/api/dispatcher/incidents/' + selectedId + '/assignments', {
        method: 'POST', body: { responder_id: responderId }
      });
      setMessage('Assignment sent. Responder must accept or decline.');
      load();
    } catch (assignmentError) { setError(assignmentError.message); }
  };

  return (
    <section className="dashboard">
      <aside className="incident-queue">
        <h1>Incident queue</h1>
        {alerts.length > 0 && <div className="alert-box">{alerts.length} active escalation alert(s)</div>}
        <div className="queue-list">
          {incidents.map(item => (
            <button key={item.id} type="button" className="queue-card" onClick={() => setSelectedId(item.id)}>
              <PriorityBadge value={item.priority} />
              <strong>{item.code}</strong>
              <span>{item.type}</span>
              <span>{item.status}</span>
            </button>
          ))}
        </div>
      </aside>

      <div className="dispatcher-main">
        <h1>Live coordination map</h1>
        {error && <p className="error">{error}</p>}
        {message && <p className="success">{message}</p>}
        <IncidentMap incident={selected} height="420px" />

        {selected && (
          <div className="verification-panel">
            <h2>{selected.code} - Assessment</h2>
            <div className="form-grid">
              <label>Priority<select value={priority} onChange={event => setPriority(event.target.value)}><option value="low">Low</option><option value="medium">Medium</option><option value="high">High</option><option value="critical">Critical</option></select></label>
              <label>Severity<select value={severity} onChange={event => setSeverity(event.target.value)}><option value="minor">Minor</option><option value="moderate">Moderate</option><option value="severe">Severe</option></select></label>
            </div>
            <div className="action-row"><button className="accept-button" onClick={() => verify('verified')}>Verify</button><button onClick={() => verify('needs_info')}>Needs information</button><button className="decline-button" onClick={() => verify('rejected')}>Reject</button></div>
          </div>
        )}

        <div className="availability">
          <h2>Nearest Active responder suggestions</h2>
          {(suggestions.length ? suggestions : responders.filter(responder => responder.status === 'active')).map(responder => (
            <article key={responder.responder_id}>
              <strong>{responder.full_name}</strong>
              <span>{responder.unit_name} - {responder.badge_label}</span>
              {responder.distance_m !== undefined && responder.distance_m !== null && <span>{Math.round(responder.distance_m)} m, about {Math.ceil((responder.eta_seconds || 0) / 60)} min</span>}
              <button className="primary-button" onClick={() => assign(responder.responder_id)}>Confirm assignment</button>
            </article>
          ))}
        </div>
      </div>
    </section>
  );
}
