/** First letters of the first two names, e.g. "Ahmed Raza Khan" is AR. */
export const initials = (name) =>
  String(name || '').trim().split(/\s+/).slice(0, 2).map((w) => w[0] || '').join('').toUpperCase();

/** The ID that stands for a patient on reports, in lists and between hospitals. */
export const patientCode = (u) => u?.uniqueId || u?.unique_id || '';
