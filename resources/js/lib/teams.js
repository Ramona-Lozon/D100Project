// Team colours for turn based mode. Team green is always friendly.
export const TEAM_STYLES = {
    green: { border: 'border-pip-500', text: 'text-pip-400', bg: 'bg-pip-500', label: 'Green (friendly)' },
    red: { border: 'border-danger', text: 'text-danger', bg: 'bg-danger', label: 'Red' },
    blue: { border: 'border-sky-500', text: 'text-sky-400', bg: 'bg-sky-500', label: 'Blue' },
    yellow: { border: 'border-amber-glow', text: 'text-amber-glow', bg: 'bg-amber-glow', label: 'Yellow' },
    purple: { border: 'border-purple-500', text: 'text-purple-400', bg: 'bg-purple-500', label: 'Purple' },
    orange: { border: 'border-orange-500', text: 'text-orange-400', bg: 'bg-orange-500', label: 'Orange' },
    grey: { border: 'border-vault-500', text: 'text-vault-300', bg: 'bg-vault-500', label: 'Grey' },
};
export const team = (t) => TEAM_STYLES[t] || TEAM_STYLES.grey;

export const titleCase = (k) => String(k).replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
