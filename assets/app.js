import './stimulus_bootstrap.js';
import * as Turbo from '@hotwired/turbo';
import './styles/app.css';

// Par défaut, Turbo désactive le bouton pendant l'envoi, et le focus du clavier est perdu.
// Avec aria-disabled, le bouton garde le focus et un double clic n'envoie qu'une requête.
Turbo.config.forms.submitter = 'aria-disabled';
