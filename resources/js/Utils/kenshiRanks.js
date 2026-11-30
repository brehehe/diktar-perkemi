export const KYU_RANK_OPTIONS = [
    { value: 'KYU 8 (Pemula)', label: 'KYU 8 (Pemula)' },
    { value: 'KYU 8', label: 'KYU 8 (Hachikyu)' },
    { value: 'KYU 7', label: 'KYU 7 (Nanakyu)' },
    { value: 'KYU 6', label: 'KYU 6 (Rokkyu)' },
    { value: 'KYU 5', label: 'KYU 5 (Gokyu)' },
    { value: 'KYU 4', label: 'KYU 4 (Yonkyu)' },
    { value: 'KYU 3', label: 'KYU 3 (Sankyu)' },
    { value: 'KYU 2', label: 'KYU 2 (Nikyu)' },
    { value: 'KYU 1', label: 'KYU 1 (Ikkyu)' },
];

export const DAN_RANK_OPTIONS = [
    { value: 'I-DAN', label: 'I-DAN (Sho-Dan)' },
    { value: 'II-DAN', label: 'II-DAN (Ni-Dan)' },
    { value: 'III-DAN', label: 'III-DAN (San-Dan)' },
    { value: 'IV-DAN', label: 'IV-DAN (Yon-Dan)' },
    { value: 'V-DAN', label: 'V-DAN (Go-Dan)' },
    { value: 'VI-DAN', label: 'VI-DAN (Roku-Dan)' },
    { value: 'VII-DAN', label: 'VII-DAN (Nana-Dan)' },
    { value: 'VIII-DAN', label: 'VIII-DAN (Hachi-Dan)' },
];

export const ALL_RANK_FILTER_OPTIONS = [
    { value: 'ALL_KYU', label: 'Semua Tingkat KYU' },
    { value: 'ALL_DAN', label: 'Semua Tingkat DAN' },
    ...KYU_RANK_OPTIONS.map((opt) => ({ value: opt.value, label: opt.value })),
    ...DAN_RANK_OPTIONS.map((opt) => ({ value: opt.value, label: opt.value })),
];

const ARABIC_TO_ROMAN_DAN = {
    1: 'I',
    2: 'II',
    3: 'III',
    4: 'IV',
    5: 'V',
    6: 'VI',
    7: 'VII',
    8: 'VIII',
};

export function normalizeRankInput(participantOrRank) {
    const raw = typeof participantOrRank === 'object' && participantOrRank !== null
        ? (participantOrRank.dan_rank ?? participantOrRank.dan_level ?? '')
        : (participantOrRank ?? '');

    const trimmed = String(raw).trim().replace(/\s+/g, ' ');
    if (!trimmed) {
        return '';
    }

    if (/^\d+$/.test(trimmed)) {
        const roman = ARABIC_TO_ROMAN_DAN[Number(trimmed)];
        return roman ? `${roman}-DAN` : `${trimmed}-DAN`;
    }

    const upper = trimmed.toUpperCase();
    if (/^KYU[-\s]?8\s*\(?PEMULA\)?$/.test(upper)) {
        return 'KYU 8 (Pemula)';
    }

    const kyuMatch = upper.match(/^KYU[-\s]?([1-8])$/) || upper.match(/^([1-8])[-\s]?KYU$/);
    if (kyuMatch) {
        return `KYU ${kyuMatch[1]}`;
    }

    const danMatch = upper.match(/^(I|II|III|IV|V|VI|VII|VIII|10|[1-9])(?:\s*-\s*|\s+)DAN$/)
        || upper.match(/^DAN(?:\s*-\s*|\s+)(I|II|III|IV|V|VI|VII|VIII|10|[1-9])$/);
    if (danMatch) {
        const token = danMatch[1];
        if (/^\d+$/.test(token)) {
            const roman = ARABIC_TO_ROMAN_DAN[Number(token)];
            return roman ? `${roman}-DAN` : `${token}-DAN`;
        }
        return `${token}-DAN`;
    }

    return trimmed;
}

export function isKyuRank(participant) {
    if (!participant) {
        return false;
    }
    if (typeof participant.is_kyu === 'boolean') {
        return participant.is_kyu;
    }
    const label = String(participant.rank_label || participant.dan_rank || participant.dan_roman || '');
    return /\bKYU\b/i.test(label);
}

export function formatRankLabel(participant) {
    if (!participant) {
        return '-';
    }

    if (participant.rank_label && participant.rank_label !== '-') {
        return participant.rank_label;
    }

    const normalized = normalizeRankInput(participant);
    if (!normalized) {
        if (participant.dan_roman && participant.dan_roman !== '-') {
            return /\bKYU\b/i.test(participant.dan_roman)
                ? participant.dan_roman
                : `DAN ${participant.dan_roman}`;
        }
        return '-';
    }

    if (/\bKYU\b/i.test(normalized)) {
        return normalized;
    }

    const roman = normalized.replace(/-DAN$/i, '');
    return `DAN ${roman}`;
}
