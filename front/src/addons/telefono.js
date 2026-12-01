/**
 * Número de teléfono para wa.me: solo dígitos, con prefijo de país.
 * Quita espacios, guiones y "+"; quita un "00" inicial; a 8 dígitos (celular de
 * Bolivia) le antepone 591, y a 0 + 8 dígitos también. Devuelve null si no
 * queda un número de 11 a 15 dígitos. Es la regla de siempre de «Enviar por
 * WhatsApp a paciente».
 */
export function normalizarTelefono (value) {
  let numero = String(value || '').replace(/\D/g, '')
  if (!numero || numero === '0') return null
  if (numero.startsWith('00')) numero = numero.slice(2)
  if (numero.length === 8) numero = `591${numero}`
  if (numero.startsWith('0') && numero.length === 9) numero = `591${numero.slice(1)}`
  return numero.length >= 11 && numero.length <= 15 ? numero : null
}

/** Celular de Bolivia normalizado (591 + 8 dígitos), o null: la regla del envío al médico. */
export function normalizarCelularBolivia (value) {
  const numero = normalizarTelefono(value)
  return numero && /^591\d{8}$/.test(numero) ? numero : null
}
