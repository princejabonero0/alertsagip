import { useEffect, useRef, useState } from 'react';
import { api } from '../api';

export default function ResponderPage() {
  const [assignments, setAssignments] = useState([]);
  const [availability, setAvailability] = useState('inactive');
  const [declineAssignment, setDeclineAssignment] = useState(null);
  const [declineReason, setDeclineReason] = useState('');
  const [gpsActive, setGpsActive] = useState(false);
  const [error, setError] = useState('');
  const gpsWatch = useRef(null);

  const load = () => api('/api/responder/assignments')
    .then(data => setAssignments(data.assignments))
    .catch(loadError => setError(loadError.message));

  useEffect(() => {
    load();
    const timer = setInterval(load, 5000);
    return () => {
      clearInterval(timer);
      if (gpsWatch.current !== null) navigator.geolocation.clearWatch(gpsWatch.current);
    };
  }, []);

  const toggleAvailability = async () => {
    const next = availability === 'active' ? 'inactive' : 'active';
    try {
      await api('/api/responder/availability', { method: 'PUT', body: { status: next } });
      setAvailability(next);
      setError('');
    } catch (availabilityError) { setError(availabilityError.message); }
  };

  const respond = async (assignment, action, reason = '') => {
    try {
      await api('/api/responder/assignments/' + assignment.id + '/response', {
        method: 'PUT', body: { action, reason }
      });
      setDeclineAssignment(null);
      setDeclineReason('');
      setError('');
      load();
    } catch (responseError) { setError(responseError.message); }
  };

  const updateStatus = async (assignment, next) => {
    try {
      await api('/api/responder/incidents/' + assignment.incident_id + '/status', {
        method: 'PUT',
        body: {
          status: next,
          activity: next === 'en_route' ? 'Responder en route' : next === 'on_scene' ? 'Responder on scene' : 'Incident resolved',
          outcome: next === 'resolved' ? 'Resolved by responder' : ''
        }
      });
      setError('');
      load();
    } catch (statusError) { setError(statusError.message); }
  };

  const toggleGps = () => {
    if (gpsWatch.current !== null) {
      navigator.geolocation.clearWatch(gpsWatch.current);
      gpsWatch.current = null;
      setGpsActive(false);
      return;
    }

    const activeAssignment = assignments.find(item => ['accepted', 'en_route', 'on_scene'].includes(item.status));
    if (!activeAssignment) {
      setError('GPS sharing starts after accepting an assignment.');
      return;
    }

    gpsWatch.current = navigator.geolocation?.watchPosition(position => {
      api('/api/responder/incidents/' + activeAssignment.incident_id + '/location', {
        method: 'POST',
        body: {
          lat: position.coords.latitude,
          lng: position.coords.longitude,
          accuracy_m: position.coords.accuracy,
          heading: position.coords.heading,
          speed_mps: position.coords.speed
        }
      }).catch(() => setError('GPS update could not be sent.'));
    }, () => setError('GPS permission or signal unavailable.'), {
      enableHighAccuracy: true,
      maximumAge: 5000,
      timeout: 10000
    });

    if (gpsWatch.current !== null) setGpsActive(true);
  };

  const pending = assignments.filter(assignment => assignment.status === 'pending');
  const live = assignments.filter(assignment => ['accepted', 'en_route', 'on_scene'].includes(assignment.status));

  return (
    <section className="page responder-dashboard">
      <div className="responder-toolbar">
        <div><p className="eyebrow">Responder</p><h1>Operations dashboard</h1></div>
        <button className={'status-toggle ' + availability} onClick={toggleAvailability}>{availability === 'active' ? 'Set inactive' : 'Set active'}</button>
      </div>

      {error && <p className="error">{error}</p>}

      <div className="responder-metrics">
        <article><strong>{pending.length}</strong><span>Awaiting response</span></article>
        <article><strong>{live.length}</strong><span>Active assignments</span></article>
        <article><strong>{gpsActive ? 'ON' : 'OFF'}</strong><span>GPS sharing</span></article>
      </div>

      <button className={'primary-button gps-button ' + (gpsActive ? 'gps-active' : '')} onClick={toggleGps}>{gpsActive ? 'Stop GPS sharing' : 'Start GPS sharing'}</button>

      <h2>Assignments</h2>
      <div className="assignment-list">
        {assignments.map(assignment => (
          <article key={assignment.id} className="assignment-card">
            <div className="assignment-heading">
              <div><strong>{assignment.code}</strong><span className={'badge priority-' + (assignment.priority || 'medium')}>{assignment.priority || 'pending'}</span></div>
              <span className={'assignment-status status-' + assignment.status}>{assignment.status.replace('_', ' ')}</span>
            </div>
            <h3>{assignment.type}</h3>
            <p>{assignment.address_text || assignment.description}</p>

            {assignment.status === 'pending' ? (
              <div className="action-row responder-actions">
                <button className="accept-button" onClick={() => respond(assignment, 'accept')}>Accept assignment</button>
                <button className="decline-button" onClick={() => setDeclineAssignment(assignment)}>Decline assignment</button>
              </div>
            ) : (
              <div className="action-row responder-actions">
                {assignment.status === 'accepted' && <button onClick={() => updateStatus(assignment, 'en_route')}>En Route</button>}
                {['accepted', 'en_route'].includes(assignment.status) && <button onClick={() => updateStatus(assignment, 'on_scene')}>On Scene</button>}
                {['accepted', 'en_route', 'on_scene'].includes(assignment.status) && <button className="resolve-button" onClick={() => updateStatus(assignment, 'resolved')}>Resolved</button>}
              </div>
            )}
          </article>
        ))}
        {!assignments.length && <p className="empty-state">No active assignments.</p>}
      </div>

      {declineAssignment && (
        <div className="dialog-backdrop" role="presentation">
          <section className="dialog-card" role="dialog" aria-modal="true" aria-labelledby="decline-title">
            <h2 id="decline-title">Decline {declineAssignment.code}</h2>
            <label>Reason<textarea value={declineReason} onChange={event => setDeclineReason(event.target.value)} rows="4" maxLength="500" placeholder="Example: currently handling another emergency" /></label>
            <div className="action-row">
              <button className="decline-button" disabled={declineReason.trim().length < 3} onClick={() => respond(declineAssignment, 'decline', declineReason)}>Confirm decline</button>
              <button onClick={() => { setDeclineAssignment(null); setDeclineReason(''); }}>Cancel</button>
            </div>
          </section>
        </div>
      )}
    </section>
  );
}
