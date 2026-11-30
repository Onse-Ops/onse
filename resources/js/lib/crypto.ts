/** 0x1234…cdef / TAbc…xyz — enough to recognise an address or hash. */
export function shortAddress(value: string, head = 6, tail = 4): string {
    return value.length > head + tail + 1
        ? `${value.slice(0, head)}…${value.slice(-tail)}`
        : value;
}
