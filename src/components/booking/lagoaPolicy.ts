export const lagoaTicketPrice = 90;
export const lagoaWarning = 'Após a emissão, a data não pode ser alterada e o valor do ingresso não será devolvido.';

const localTime = new Intl.DateTimeFormat('sv-SE', {
  timeZone: 'America/Sao_Paulo', year: 'numeric', month: '2-digit', day: '2-digit',
  hour: '2-digit', hourCycle: 'h23',
});

export function lagoaRestriction(date: string, now: Date) {
  const [today, hour] = localTime.format(now).split(' ');
  if (date < today) return 'Encerrado';
  if (new Date(date + 'T00:00:00Z').getUTCDay() === 1) return 'Fechado';
  if (date === today && Number(hour) >= 14) return 'Encerrado';
  return '';
}
