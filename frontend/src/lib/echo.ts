import { createRealtime } from './realtime';

function getToken(): string {
  try {
    return sessionStorage.getItem('special_delicacies_token') ?? '';
  } catch {
    return '';
  }
}

const echo = createRealtime(getToken);

export default echo;
