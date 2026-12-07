import './bootstrap';

import Alpine from 'alpinejs';
import { shrinkBanner } from './banner';

window.Alpine = Alpine;
window.shrinkBanner = shrinkBanner;

Alpine.start();
