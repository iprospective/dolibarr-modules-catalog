// Point d'entrée du catalogue (RM3955) : chaque comportement est un module (assets/modules/),
// servi par AssetMapper et minifié à la compilation (sensiolabs/minify-bundle).
import { initNav } from './modules/nav.js';
import { initAllColumns } from './modules/columns.js';
import { initLists } from './modules/lists.js';
import { initModals } from './modules/modal.js';
import { initGalleries } from './modules/gallery.js';
import { initFeaturePickers } from './modules/features.js';

initNav();
initAllColumns();
initLists();
initModals();
initGalleries();
initFeaturePickers();
