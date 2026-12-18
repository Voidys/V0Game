/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { qs, show, hide, post, pageData } from '../../app/core.js';
import { Dialog } from '../../app/dialog.js';

/** Removes tags from a string. */
const stripHTML = (string) => string.replace(/<(.|\n)*?>/g, '');

/** Reply subject: prefixes "Re: " or raises an existing "Re[n]: " to "Re[n+1]: "; tags are stripped. */
export const createAnswer = (subject) => {
  const answer = stripHTML(subject).trim();
  const prefixes = answer.match(/^(?:Re(?:\[(\d+)\])?:\s*)+/i);

  if (!prefixes) {
    return `Re: ${answer}`;
  }

  const [prefix] = prefixes;
  const levels = (prefix.match(/Re\[(\d+)\]/gi) || []).map((level) => parseInt(level.match(/\d+/)[0], 10));
  const replyLevel = Math.max(1, ...levels);

  return `Re[${replyLevel + 1}]: ${answer.substr(prefix.length)}`;
};

let selectBox;
let request = null;

// state of the write / forward dialog (from the data island, see initWriteDialog)
let write = { searchNote: '', searchNoUser: '', emptyText: '', messageGroup: '', messageID: 0 };
let receiver = [];

// localStorage draft of a new message (per user and initial receiver set)
const DRAFT_PREFIX = 'messages.draft.';
let draftKey = '';
let draftTimer = 0;
let draftNote = null;

const draftStorageGet = (key) => {
  try {
    return localStorage.getItem(key);
  } catch {
    return null;
  }
};
const draftStorageSet = (key, value) => {
  try {
    localStorage.setItem(key, value);
  } catch {
    /* storage unavailable: the draft only lives in the open dialog */
  }
};
const draftStorageRemove = (key) => {
  try {
    localStorage.removeItem(key);
  } catch {
    /* ignore */
  }
};

/** Shows or hides the "draft restored / discard draft" note above the write form. */
const setDraftNote = (visible) => {
  if (!draftNote) return;
  draftNote.hidden = !visible;
  const label = draftNote.querySelector('#message-draft-text');
  if (label) label.textContent = write.draftRestored ?? 'Draft restored';
  const discard = draftNote.querySelector('#message-draft-discard');
  if (discard) discard.textContent = write.draftDiscard ?? 'Discard draft';
};

/** Cancels a pending debounce and removes the stored draft of the open write dialog. */
const clearDraft = () => {
  if (draftTimer) {
    clearTimeout(draftTimer);
    draftTimer = 0;
  }
  if (draftKey) draftStorageRemove(draftKey);
  setDraftNote(false);
};

/** Persists a snapshot of the subject and body of a new message (removes the entry when both are empty). */
const saveDraft = (snapshot, key) => {
  draftTimer = 0;
  if (!key) return;
  if (snapshot.subject.trim() === '' && snapshot.text.trim() === '') {
    draftStorageRemove(key);
    setDraftNote(false);
    return;
  }
  draftStorageSet(key, JSON.stringify({ subject: snapshot.subject, text: snapshot.text, at: Date.now() }));
};

const scheduleDraftSave = () => {
  if (write.action !== 'write' || !draftKey) return;
  const subject = qs('#subject');
  const text = qs('#text');
  if (!subject || !text) return;
  const snapshot = { subject: subject.value, text: text.value };
  const key = draftKey;
  if (draftTimer) clearTimeout(draftTimer);
  draftTimer = setTimeout(() => saveDraft(snapshot, key), 400);
};

/**
 * Sets up the message draft for the write dialog now in the DOM: restores a stored draft for the same user and
 * initial receiver set, wires the discard button and debounced autosave. Runs once per rendered form.
 */
const setupDraft = () => {
  if (write.action !== 'write') return;
  const form = qs('#message');
  const subject = qs('#subject');
  const text = qs('#text');
  if (!form || !subject || !text || form.dataset.draftBound === '1') return;
  form.dataset.draftBound = '1';
  draftNote = document.getElementById('message-draft-note');
  const initial = { subject: subject.value, text: text.value };
  const receiverKey = [...receiver].map(Number).sort((a, b) => a - b).join(',');
  draftKey = `${DRAFT_PREFIX}${Number(write.userId) || 0}.${receiverKey}`;

  let saved = null;
  try {
    saved = JSON.parse(draftStorageGet(draftKey) ?? 'null');
  } catch {
    saved = null;
  }
  if (saved && typeof saved === 'object') {
    const savedSubject = typeof saved.subject === 'string' ? saved.subject : initial.subject;
    const savedText = typeof saved.text === 'string' ? saved.text : initial.text;
    if (savedSubject !== initial.subject || savedText !== initial.text) {
      subject.value = savedSubject;
      text.value = savedText;
      const counter = document.getElementById('cntChars');
      if (counter) counter.textContent = String(savedText.length);
      setDraftNote(true);
    }
  }

  document.getElementById('message-draft-discard')?.addEventListener('click', () => {
    if (draftKey) draftStorageRemove(draftKey);
    if (draftTimer) {
      clearTimeout(draftTimer);
      draftTimer = 0;
    }
    subject.value = initial.subject;
    text.value = initial.text;
    const counter = document.getElementById('cntChars');
    if (counter) counter.textContent = String(initial.text.length);
    setDraftNote(false);
    subject.focus();
  });
  subject.addEventListener('input', scheduleDraftSave);
  text.addEventListener('input', scheduleDraftSave);
};

/** (re)reads the write dialog's data island; receiver = ids of the chosen players */
export const initWriteDialog = () => {
  selectBox = qs('.select-box');
  if (!document.getElementById('message-write-data')) return;
  write = pageData('message-write-data');
  receiver = write.action === 'write' ? Object.values(write.receiverList ?? {}).map((r) => r.id) : [];
  setupDraft();
};

/** POSTs a message form to the server (JSON answer), shows the answer text in an alert and closes the modal afterwards. */
const sendAndClose = async (url, data) => {
  const result = await post(url, data, 'json');
  if (write.action === 'write') clearDraft();
  Dialog.alert(result, () => Dialog.close());
};

/** Send button of the write dialog: refuses an empty text, otherwise sends subject, text, group and the chosen receivers. */
export const check = () => {
  if (receiver.length === 0) {
    Dialog.alert(write.noReceiver);
    return false;
  }
  const text = qs('#text').value;
  if (text.length === 0) {
    Dialog.alert(write.emptyText);
    return false;
  }
  sendAndClose(`${write.sendUrl}?ajax=1`, {
    'to[]': receiver,
    subject: qs('#subject').value,
    text,
    groupid: write.messageGroup,
  });
};

/** Forward dialog: sends the message id to the chosen receivers. */
export const checkForward = () => {
  if (receiver.length === 0) {
    Dialog.alert(write.noReceiver);
    return false;
  }
  sendAndClose(`${write.forwardUrl}?ajax=1`, {
    id: write.messageID,
    'to[]': receiver,
  });
};

/** A line in the receiver search box. */
const searchNote = (text) => `<div class="select-box-option">${text}</div>`;

/** Adds a receiver (once) to the list and the form. */
const addUser = (id, username) => {
  hide(selectBox);
  qs('#to').value = '';
  selectBox.innerHTML = '';

  if (receiver.includes(id)) {
    return;
  }
  receiver.push(id);
  const entry = document.createElement('div');
  entry.className = 'receiver';
  entry.id = `receiver-${id}`;
  entry.append(`${username} `);
  const remove = document.createElement('button');
  remove.type = 'button';
  remove.className = 'receiver__remove';
  remove.setAttribute('aria-label', write.removeReceiver);
  remove.title = write.removeReceiver;
  remove.innerHTML = '<svg class="icon" aria-hidden="true"><use href="./styles/resource/icons/lucide.svg#i-x"></use></svg>';
  remove.addEventListener('click', () => removeUser(id));
  entry.append(remove);
  qs('#receiver-list').append(entry);
};

/** Removes a receiver from the list and the form. */
export const removeUser = (id) => {
  receiver = receiver.filter((value) => value !== id);
  qs(`#receiver-${id}`)?.remove();
};

/** Player search of the write dialog: from 3 characters asks the server (`usersUrl` route, JSON), cancelling an older request, and lists the matches that are not yet receivers. */
export const loadUser = async () => {
  const searchtext = qs('#to').value.trim();

  request?.abort();

  if (searchtext.length < 3) {
    selectBox.innerHTML = searchNote(write.searchNote);
    return;
  }

  request = new AbortController();
  let data;
  try {
    const query = new URLSearchParams({ searchtext, ajax: 1 });
    const response = await fetch(`${write.usersUrl}?${query}`, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      signal: request.signal,
    });
    data = await response.json();
  } catch (error) {
    return; // aborted by a newer search
  }

  if (data.error || data.length === 0) {
    selectBox.innerHTML = searchNote(write.searchNoUser);
  } else {
    selectBox.innerHTML = '';
    for (const user of data) {
      if (receiver.includes(user.id)) {
        continue;
      }
      const option = document.createElement('div');
      option.className = 'select-box-option';
      option.textContent = user.username;
      option.addEventListener('click', () => addUser(user.id, user.username));
      selectBox.append(option);
    }
  }
  if (selectBox.innerHTML === '') {
    selectBox.innerHTML = searchNote(write.searchNoUser);
  }
};

/** Hides the search result box after a short delay, so a click on a result still registers. */
export const hideSearch = () => {
  setTimeout(() => hide(selectBox), 100);
};

export const showSearch = () => {
  // .select-box is display:none in the stylesheet, so an empty inline value would keep it hidden
  show(selectBox, 'block');
  loadUser();
};
