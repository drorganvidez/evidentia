const DRAFT_KEY_PATTERNS = [
    /^evidentia\.form-draft\.v1:([^:]+):(evidence|minutes):/,
    /^(?:evidence|minutes)\.form-draft\.v1:([^:]+):/,
];

function belongsToUser(key, userId) {
    return DRAFT_KEY_PATTERNS.some((pattern) => {
        const match = key.match(pattern);

        return match && match[1] === String(userId);
    });
}

export function clearFormDrafts(userId) {
    if (!userId) {
        return;
    }

    const keys = [];

    for (let index = 0; index < localStorage.length; index++) {
        const key = localStorage.key(index);

        if (key && belongsToUser(key, userId)) {
            keys.push(key);
        }
    }

    keys.forEach((key) => localStorage.removeItem(key));
}
