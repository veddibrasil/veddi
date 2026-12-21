// Primeiro import: com o bundle de um deploy novo injetado por wire:navigate, recarrega a aba
// antes de qualquer listener ser ligado duas vezes (ver bundle-guard.js).
import './admin/bundle-guard.js';
import QRCode from 'qrcode';
window.QRCode = QRCode;

import './admin/confirm-modal.js';
import './admin/flux-label-click.js';
import './admin/sidebar-scroll.js';
import './admin/focus-flow.js';
import './admin/list-memory.js';
import './admin/order-show.js';
import './admin/report-tooltip.js';
import './admin/pdv-app.js';
import './admin/stock-scanner.js';
import './admin/camera-scanner.js';
import './admin/orders-kanban.js';
import './admin/ifood-countdown.js';
import './admin/floor-map.js';
import './admin/order-notification-sound.js';
import './admin/products-reorder.js';
import './admin/kitchen-print.js';
import './admin/print-agent-boot.js';
import './admin/printer-computer.js';
import './admin/whatsapp-signup.js';
import './chat/map-picker.js';
import './chat/branch-locator.js';
import './chat/chat-app.js';

import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;

window.Echo = new Echo({
    broadcaster: 'reverb',
    key: import.meta.env.VITE_REVERB_APP_KEY,
    wsHost: import.meta.env.VITE_REVERB_HOST,
    wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
    wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
    forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
    enabledTransports: ['ws', 'wss'],
});
