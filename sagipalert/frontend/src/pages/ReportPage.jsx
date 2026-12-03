import { useEffect, useState } from 'react';
import { api } from '../api';
import { queueReport, queuedCount, submitQueued } from '../offline';
import { useApp } from '../context/AppContext';
import { t } from '../i18n';

const getDeviceId = () => {
  let id = localStorage.getItem('sagip_device_id');
  if (!id) {
    id = crypto.randomUUID();
    localStorage.setItem('sagip_device_id', id);
  }
  return id;
};

export default function ReportPage() {
  const { user, language } = useApp();
  const [barangays, setBarangays] = useState([]);
  const [queued, setQueued] = useState(0);
  const [result, setResult] = useState(null);
  const [error, setError] = useState('');
  const [otp, setOtp] = useState('');
  const [otpSent, setOtpSent] = useState(false);
  const [phoneVerified, setPhoneVerified] = useState(Boolean(user));
  const [form, setForm] = useState({
    type: 'other', description: '', phone: user?.phone || '', device_id: getDeviceId(),
    reporter_name: user?.full_name || '', location_source: 'gps', lat: '', lng: '', address: '',
    barangay_id: '', is_panic: false, client_report_id: crypto.randomUUID()
  });

  useEffect(() => {
    api('/api/barangays').then(data => setBarangays(data.barangays)).catch(() => {});
    queuedCount().then(setQueued).catch(() => {});
    const sync = () => submitQueued(api).then(() => queuedCount()).then(setQueued).catch(() => {});
    window.addEventListener('online', sync);
    return () => window.removeEventListener('online', sync);
  }, []);

  const change = event => {
    const value = event.target.type === 'checkbox' ? event.target.checked : event.target.value;
    setForm(previous => ({ ...previous, [event.target.name]: value }));
  };

  const gps = () => navigator.geolocation?.getCurrentPosition(
    position => setForm(previous => ({
      ...previous,
      lat: String(position.coords.latitude),
      lng: String(position.coords.longitude),
      location_source: 'gps'
    })),
    () => setError('Unable to access device GPS. Enter a manual address or barangay instead.'),
    { enableHighAccuracy: true, timeout: 10000 }
  );

  const panicReport = () => {
    setForm(previous => ({ ...previous, is_panic: true }));
    navigator.geolocation?.getCurrentPosition(
      position => setForm(previous => ({
        ...previous,
        is_panic: true,
        lat: String(position.coords.latitude),
        lng: String(position.coords.longitude),
        location_source: 'gps'
      })),
      () => setError('GPS is unavailable. A manual location is required before submission.'),
      { enableHighAccuracy: true, timeout: 10000 }
    );
  };

  const submit = async event => {
    event.preventDefault();
    setError('');

    if (!user && !phoneVerified) {
      setError('Verify the mobile number with OTP before submitting.');
      return;
    }

    const payload = {
      ...form,
      barangay_id: form.barangay_id ? Number(form.barangay_id) : null,
      lat: form.lat ? Number(form.lat) : null,
      lng: form.lng ? Number(form.lng) : null
    };

    if (!navigator.onLine) {
      await queueReport(payload);
      setQueued(await queuedCount());
      setError(t(language, 'queued'));
      return;
    }

    try {
      const data = await api('/api/reports', { method: 'POST', body: payload });
      setResult(data);
    } catch (submitError) {
      setError(submitError.message);
    }
  };

  const sendOtp = async () => {
    setError('');
    try {
      await api('/api/reports/otp/send', {
        method: 'POST',
        body: { phone: form.phone, device_id: form.device_id }
      });
      setOtpSent(true);
    } catch (otpError) {
      setError(otpError.message);
    }
  };

  const verifyOtp = async () => {
    setError('');
    try {
      await api('/api/reports/otp/verify', {
        method: 'POST',
        body: { phone: form.phone, device_id: form.device_id, otp }
      });
      setPhoneVerified(true);
      setOtpSent(false);
    } catch (otpError) {
      setError(otpError.message);
    }
  };

  if (result) {
    return (
      <section className="narrow-card">
        <h1>Report submitted</h1>
        <p>Tracking code: <strong>{result.incident_code}</strong></p>
        {result.possible_duplicate && <p className="queued">A possible duplicate was flagged for dispatcher review.</p>}
        <a className="primary-button" href={'/track/' + result.tracking_token}>Open tracking page</a>
      </section>
    );
  }

  return (
    <section className="page report-page">
      <h1>{t(language, 'reportIncident')}</h1>
      <div className="privacy">{t(language, 'privacy')}</div>
      {queued > 0 && <div className="queued">{queued} report(s) queued offline</div>}

      <button type="button" className="panic-button" onClick={panicReport}>{t(language, 'panic')}</button>

      <form onSubmit={submit}>
        <div className="form-grid">
          <label>{t(language, 'incidentType')}<select name="type" value={form.type} onChange={change}><option value="vehicular">Vehicular accident</option><option value="fire">Fire</option><option value="medical">Medical emergency</option><option value="disaster">Natural disaster</option><option value="other">Other public safety</option></select></label>
          <label>Reporter name<input name="reporter_name" value={form.reporter_name} onChange={change} /></label>
          <label>{t(language, 'mobileNumber')}*<input name="phone" value={form.phone} onChange={change} placeholder="09XX XXX XXXX" required /></label>
        </div>

        <label>Description<textarea name="description" value={form.description} onChange={change} rows="4" /></label>
        <div className="location-controls">
          <button type="button" onClick={gps}>{t(language, 'useGps')}</button>
          <label>Latitude<input name="lat" value={form.lat} onChange={change} /></label>
          <label>Longitude<input name="lng" value={form.lng} onChange={change} /></label>
          <label>Manual address<input name="address" value={form.address} onChange={change} /></label>
          <label>Barangay<select name="barangay_id" value={form.barangay_id} onChange={change}><option value="">Select barangay</option>{barangays.map(barangay => <option key={barangay.id} value={barangay.id}>{barangay.name}</option>)}</select></label>
        </div>

        <label className="checkbox"><input type="checkbox" name="is_panic" checked={form.is_panic} onChange={change} /> {t(language, 'panic')}</label>
        {error && <p className={error.includes('queued') || error.includes('Na-queue') ? 'queued' : 'error'}>{error}</p>}
        <button className="report-submit" type="submit" disabled={!user && !phoneVerified}>{t(language, 'submit')}</button>
      </form>

      {!user && (
        <div className="otp-section">
          <h2>{t(language, 'verifyMobile')}</h2>
          <p>Enter your mobile number and the 6-digit OTP sent to that number.</p>
          <div className="otp-controls">
            <input type="text" value={otp} onChange={event => setOtp(event.target.value.replace(/[^0-9]/g, ''))} placeholder="6-digit OTP" maxLength="6" disabled={!otpSent} />
            <button type="button" onClick={verifyOtp} disabled={!otpSent || otp.length !== 6}>{t(language, 'verifyOtp')}</button>
          </div>
          {phoneVerified && <p className="success">Mobile number verified.</p>}
          <button type="button" onClick={sendOtp} disabled={otpSent || !form.phone || !form.device_id} className="primary-button">{otpSent ? t(language, 'otpSent') : t(language, 'sendOtp')}</button>
        </div>
      )}
    </section>
  );
}
