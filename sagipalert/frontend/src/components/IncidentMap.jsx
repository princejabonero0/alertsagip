import { MapContainer, TileLayer, Marker, Popup, Circle } from 'react-leaflet';
import L from 'leaflet';

const responderIcon = L.divIcon({ className: 'responder-marker', html: '🚑', iconSize: [34, 34] });
const incidentIcon = L.divIcon({ className: 'incident-marker', html: '!', iconSize: [34, 34] });

export default function IncidentMap({ incident, responder, center, zoom = 15, height = '420px' }) {
  const incidentCenter = incident?.lat && incident?.lng
    ? [Number(incident.lat), Number(incident.lng)]
    : center || [10.2440, 123.7960];

  return (
    <div style={{ height }}>
      <MapContainer center={incidentCenter} zoom={zoom} style={{ height: '100%', width: '100%' }}>
        <TileLayer attribution="&copy; OpenStreetMap contributors" url="https://{s}.tile.openstreetmap.org/{z}/{x}/{y}/{z}.png" />
        {incident && <Marker position={[Number(incident.lat), Number(incident.lng)]} icon={incidentIcon}><Popup>Incident: {incident.code || incident.type}</Popup></Marker>}
        {incident?.lat && incident?.lng && <Circle center={[Number(incident.lat), Number(incident.lng)]} radius={150} pathOptions={{ color: '#c62828' }} />}
        {responder?.lat && responder?.lng && <Marker position={[Number(responder.lat), Number(responder.lng)]} icon={responderIcon}><Popup>{responder.name || responder.unit_name || 'Responder'}<br />{responder.status || 'En route'}</Popup></Marker>}
      </MapContainer>
    </div>
  );
}
