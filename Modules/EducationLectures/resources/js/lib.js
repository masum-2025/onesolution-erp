/** Lecture status -> badge tone. */
export function statusTone(status) {
    return { draft: 'neutral', waiting: 'warn', published: 'ok', withdrawn: 'bad' }[status] ?? 'neutral';
}

/** A file size people read: "820 KB", "2.4 MB". */
export function sizeText(bytes, format = (value) => String(value)) {
    if (bytes < 1024 * 1024) return `${format(Math.max(1, Math.round(bytes / 1024)))} KB`;
    return `${format(Math.round((bytes / (1024 * 1024)) * 10) / 10)} MB`;
}

/** Whether a link is an https link (the server checks the site against the rule). */
export function looksLikeVideo(url) {
    if (!url) return true;
    try {
        return new URL(url).protocol === 'https:';
    } catch {
        return false;
    }
}

/** The extensions the file picker offers, from the content types the server takes. */
export function acceptList(types) {
    return (types ?? []).map((ext) => `.${ext}`).join(',');
}

/** Homework status -> badge tone. */
export function homeworkTone(status) {
    return { draft: 'neutral', published: 'ok', closed: 'brand', withdrawn: 'bad' }[status] ?? 'neutral';
}

/** An answer's status -> badge tone. */
export function answerTone(status) {
    return { submitted: 'warn', checked: 'ok', redo: 'bad' }[status] ?? 'neutral';
}

/** A live class's state (upcoming, on, over, cancelled) -> badge tone. */
export function liveTone(state) {
    return { upcoming: 'brand', on: 'ok', over: 'neutral', cancelled: 'bad' }[state] ?? 'neutral';
}

/** A file the rules let through by size (the server checks it again, and its content). */
export function fileFits(file, rules) {
    return file.size <= (rules?.max_file_kb ?? 10240) * 1024;
}

/** A day in YYYY-MM-DD moved by some days (calendar days, no clock). */
export function addDays(day, days) {
    const date = new Date(`${day}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + days);
    return date.toISOString().slice(0, 10);
}
