// Entry point for the project deck (/chat/presentation). The import map in the page maps
// "@hotwired/stimulus" to the vendored copy served next to this file.
import { Application } from '@hotwired/stimulus';
import PresentationController from './presentation_controller.js';

Application.start().register('presentation', PresentationController);
