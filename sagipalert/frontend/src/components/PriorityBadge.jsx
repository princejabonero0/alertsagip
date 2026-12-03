export default function PriorityBadge({ value }) {
  const priority = value || 'pending';
  return <span className={'badge priority-' + priority}>{priority}</span>;
}
