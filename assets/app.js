import './app.scss';
import { Application } from '@hotwired/stimulus';
import ScannerController from './controllers/scanner_controller';
import GroupController    from './controllers/group_controller';

const app = Application.start();
app.register('scanner', ScannerController);
app.register('group',   GroupController);
