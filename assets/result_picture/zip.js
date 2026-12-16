// Several pictures in one file for a computer: a plain zip without compression (a JPEG does not get smaller)
const TABLE = Array.from({ length: 256 }, (_, n) => {
    let value = n;
    for (let k = 0; k < 8; k++) value = value & 1 ? 0xedb88320 ^ (value >>> 1) : value >>> 1;

    return value >>> 0;
});

function checksum(bytes) {
    let value = 0xffffffff;
    for (const byte of bytes) value = TABLE[(value ^ byte) & 255] ^ (value >>> 8);

    return (value ^ 0xffffffff) >>> 0;
}

/** Days since 1980 the way MS-DOS wrote them - some computers show a file without a date as broken */
function stamp(date) {
    return [
        (date.getHours() << 11) | (date.getMinutes() << 5) | (date.getSeconds() >> 1),
        (Math.max(0, date.getFullYear() - 1980) << 9) | ((date.getMonth() + 1) << 5) | date.getDate(),
    ];
}

export async function zip(files, name) {
    const parts = [],
        directory = [];
    let offset = 0;

    for (const file of files) {
        const bytes = new Uint8Array(await file.arrayBuffer()),
            path = new TextEncoder().encode(file.name),
            sum = checksum(bytes),
            [time, day] = stamp(new Date(file.lastModified)),
            local = new DataView(new ArrayBuffer(30)),
            entry = new DataView(new ArrayBuffer(46));
        local.setUint32(0, 0x04034b50, true);
        entry.setUint32(0, 0x02014b50, true);
        entry.setUint16(4, 20, true);
        entry.setUint32(42, offset, true);
        // The same fields, two bytes further in the directory's entry
        for (const [view, at] of [[local, 4], [entry, 6]]) {
            view.setUint16(at, 20, true);
            view.setUint16(at + 6, time, true);
            view.setUint16(at + 8, day, true);
            view.setUint32(at + 10, sum, true);
            view.setUint32(at + 14, bytes.length, true);
            view.setUint32(at + 18, bytes.length, true);
            view.setUint16(at + 22, path.length, true);
        }
        parts.push(local.buffer, path, bytes);
        directory.push(entry.buffer, path);
        offset += 30 + path.length + bytes.length;
    }

    const length = directory.reduce((sum, part) => sum + part.byteLength, 0),
        end = new DataView(new ArrayBuffer(22));
    end.setUint32(0, 0x06054b50, true);
    end.setUint16(8, files.length, true);
    end.setUint16(10, files.length, true);
    end.setUint32(12, length, true);
    end.setUint32(16, offset, true);

    return new File([...parts, ...directory, end.buffer], name, { type: 'application/zip' });
}
