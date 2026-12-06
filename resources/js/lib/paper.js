import { appUrl } from './basePath';
import { currentOrganization, session } from './session';
import { textIn } from './texts';

/**
 * What the company's own papers carry (BR-1), from General settings: never
 * the platform's or a partner's name or logo. Null in a group and in the
 * partner console. `source` is /api/me's context.paper, or a form's preview;
 * `locale` for a paper printed in another language than the screen's.
 */
export function companyPaper(source = session.me?.context?.paper, locale = undefined) {
    if (!source) return null;
    const registrations = (source.registrations ?? []).filter((item) => item.label && item.number).map((item) => `${item.label}: ${item.number}`);
    return {
        companyId: source.company_id ?? null,
        name: textIn(source.name, locale),
        address: textIn(source.address, locale),
        contacts: [source.phone, source.email, source.website].filter(Boolean).join(' · '),
        registrations: registrations.join(' · '),
        footer: textIn(source.footer, locale),
        logo: source.logo_url ? appUrl(source.logo_url) : null,
    };
}

/** The branch or department being worked in, for a paper that is the unit's own; null at the company itself. */
export function paperUnit() {
    const unit = currentOrganization();
    const paper = session.me?.context?.paper;
    return unit && paper && unit.id !== paper.company_id ? unit.name : null;
}

/** Lines above an exported sheet or document: who it is from. */
export function paperLines(paper = companyPaper()) {
    return paper ? [paper.name, paperUnit(), paper.address.replace(/\s*\n\s*/g, ', '), paper.contacts, paper.registrations].filter(Boolean) : [];
}

/** The logo as PNG with its size, for a Word file (which reads no WebP); null when it cannot be read. */
export async function paperLogo(paper = companyPaper(), height = 48) {
    if (!paper?.logo) return null;
    try {
        const image = new Image();
        image.src = paper.logo;
        await image.decode();
        const canvas = document.createElement('canvas');
        canvas.width = image.naturalWidth;
        canvas.height = image.naturalHeight;
        canvas.getContext('2d').drawImage(image, 0, 0);
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
        const scale = Math.min(height / image.naturalHeight, 240 / image.naturalWidth);
        return { data: await blob.arrayBuffer(), width: Math.round(image.naturalWidth * scale), height: Math.round(image.naturalHeight * scale) };
    } catch {
        return null;
    }
}
