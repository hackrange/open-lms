/* -*- Mode: javascript; indent-tabs-mode: nil; c-basic-offset: 2 -*- */
/*
 * OpenLMS color theme for SOGo webmail.
 * Author: Tim Rice
 *
 * Loaded through SOGoUIAdditionalJSFiles in /etc/sogo/sogo.conf.
 * Colors follow the LMS default palette.
 */
(function() {
  'use strict';

  angular.module('SOGo.Common')
    .config(configure);

  configure.$inject = ['$mdThemingProvider'];
  function configure($mdThemingProvider) {

    // A100 is near-white on purpose: SOGo uses the accent's hue-1 for the
    // center list toolbar.
    $mdThemingProvider.definePalette('openlms-red', {
      '50': 'fde8e7', '100': 'fbc6c3', '200': 'f6928c', '300': 'f05d54',
      '400': 'e8352a', '500': 'df1a0d', '600': 'd71105', '700': 'b80e04',
      '800': '990c03', '900': '7a0902',
      'A100': 'fafafa', 'A200': 'ff5245', 'A400': 'f21a0b', 'A700': 'd71105',
      'contrastDefaultColor': 'light',
      'contrastDarkColors': ['50', '100', '200', 'A100']
    });

    $mdThemingProvider.definePalette('openlms-dark', {
      '50': 'f2f2f2', '100': 'd9d9d9', '200': 'bfbfbf', '300': 'a6a6a6',
      '400': '7a7a7a', '500': '4d4d4d', '600': '333333', '700': '262626',
      '800': '1a1a1a', '900': '0e0e0e',
      'A100': 'e0e0e0', 'A200': '9e9e9e', 'A400': '3d3d3d', 'A700': '0e0e0e',
      'contrastDefaultColor': 'light',
      'contrastDarkColors': ['50', '100', '200', '300', 'A100', 'A200']
    });

    $mdThemingProvider.definePalette('openlms-grey', $mdThemingProvider.extendPalette('grey', {
      '200': 'f4f4f4',   // selected sidebar item, right panel, menus
      '300': 'ebebeb',   // sidebar
      '1000': '4d4d4d'   // busy periods in the attendees editor
    }));

    $mdThemingProvider.theme('default')
      .primaryPalette('openlms-dark', {
        'default': '900',  // top toolbars
        'hue-1': '800',
        'hue-2': '900',    // sidebar toolbar
        'hue-3': 'A700'
      })
      .accentPalette('openlms-red', {
        'default': '600',  // floating action buttons, highlights
        'hue-1': 'A100',   // center list toolbar
        'hue-2': '300',
        'hue-3': 'A700'
      })
      .backgroundPalette('openlms-grey');

    $mdThemingProvider.generateThemesOnDemand(false);
  }

  // Fixes the theme cannot reach, scoped to .sg-login (login) or
  // #mailEditor (compose). Appended last in <head> so it wins.
  var loginCss = [
    '.sg-login label, .sg-login .md-input, .sg-login md-icon, .sg-login .md-select-value,',
    '.sg-login .md-select-icon, .sg-login md-switch .md-label, .sg-login .password-lost-link,',
    '.sg-login md-input-container.md-input-focused label, .sg-login md-input-container.md-input-has-value label,',
    '.sg-login [ng-message], .sg-login .md-input-message-animation',
    '{ color: #ffffff !important; }',
    '.sg-login .md-input { border-bottom-color: rgba(255,255,255,0.7) !important; caret-color: #ffffff; }',
    '.sg-login md-input-container.md-input-focused .md-input { border-bottom-color: #ffffff !important; }',
    '.sg-login .md-input::placeholder { color: rgba(255,255,255,0.7); }',
    // submit button
    '.sg-login .md-button.md-fab { background-color: #0e0e0e !important; color: #ffffff !important; }',
    '.sg-login .md-button.md-fab:not([disabled]):hover { background-color: #262626 !important; }',
    '.sg-login .md-button.md-fab[disabled] { background-color: rgba(14,14,14,0.45) !important; }',
    '.sg-login .md-button.md-fab md-icon { color: #ffffff !important; }',
    // From picker in the dark compose toolbar
    '#mailEditor md-toolbar md-autocomplete, #mailEditor md-toolbar md-autocomplete md-autocomplete-wrap',
    '{ background-color: #ffffff !important; }',
    '#mailEditor md-toolbar md-autocomplete input, #mailEditor md-toolbar md-autocomplete md-icon,',
    '#mailEditor md-toolbar md-autocomplete button { color: #0e0e0e !important; }',
    '#mailEditor md-toolbar md-autocomplete input::placeholder { color: #686868 !important; }',
    // browser autofill
    '.sg-login input:-webkit-autofill, .sg-login input:-webkit-autofill:focus {',
    '  -webkit-text-fill-color: #ffffff; -webkit-box-shadow: 0 0 0 1000px #d71105 inset; caret-color: #ffffff; }'
  ].join('\n');

  // example.net passwords come from the LMS, so hide the password form
  // and show a note instead.
  var lmsProfileUrl = 'https://lms.example.com/profile.php';
  var lmsPasswordCss = [
    'div:has(> md-input-container > input[ng-model="app.passwords.oldPassword"]),',
    'div:has(> md-button[ng-click="app.changePassword()"]) { display: none !important; }',
    '#openlms-lms-password-note { margin: 8px 0 16px; font-size: 14px; line-height: 1.5; }',
    '#openlms-lms-password-note a { color: #d71105; text-decoration: underline; }'
  ].join('\n');

  // Runs whenever the preferences form is rendered.
  function addLmsPasswordNote() {
    var field = document.querySelector('input[ng-model="app.passwords.oldPassword"]');
    if (!field || document.getElementById('openlms-lms-password-note')) {
      return;
    }
    var row = field.closest('div[layout="row"]');
    if (!row || !row.parentNode) {
      return;
    }
    var note = document.createElement('p');
    note.id = 'openlms-lms-password-note';
    var link = document.createElement('a');
    link.href = lmsProfileUrl;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    link.textContent = 'LMS profile page';
    note.appendChild(document.createTextNode(
      'Your example.net password is your LMS password. To change it, use your '));
    note.appendChild(link);
    note.appendChild(document.createTextNode(
      '. After you change it, wait about a minute before signing in to email with the new password.'));
    row.parentNode.insertBefore(note, row);
  }

  function isLmsMailbox() {
    return /@OpenLMS\.net$/i.test(String(window.UserLogin || '')) ||
      /@OpenLMS\.net$/i.test(String(window.UserEmail || ''));
  }

  function addLoginCss() {
    if (document.getElementById('openlms-login-css')) {
      return;
    }
    var style = document.createElement('style');
    style.id = 'openlms-login-css';
    style.appendChild(document.createTextNode(loginCss + (isLmsMailbox() ? '\n' + lmsPasswordCss : '')));
    document.head.appendChild(style);
    if (isLmsMailbox() && window.MutationObserver) {
      new MutationObserver(addLmsPasswordNote).observe(document.body, { childList: true, subtree: true });
      addLmsPasswordNote();
    }
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', addLoginCss);
  } else {
    addLoginCss();
  }
})();
