const LONGEST = 2400;
/** A long receipt or screenshot stays wide enough to read. */
const NARROWEST = 1200;

/**
 * A photo from a phone, small enough to send on a weak connection and still
 * readable. Drawing it anew also leaves out what the phone wrote into the file,
 * such as where it was taken. Anything else, or a photo this browser can't
 * open, stays as it is.
 */
export async function shrinkPhoto(file: File): Promise<File> {
    if (!/^image\/(jpeg|png|webp|heic|heif)$/.test(file.type)) {
        return file;
    }
    try {
        const photo = await createImageBitmap(file);
        const long = Math.max(photo.width, photo.height);
        const short = Math.min(photo.width, photo.height);
        const scale = Math.min(1, Math.max(LONGEST / long, NARROWEST / short));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(photo.width * scale);
        canvas.height = Math.round(photo.height * scale);
        const context = canvas.getContext('2d');
        if (!context) {
            return file;
        }
        // A see-through screenshot would turn black in a JPEG.
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(photo, 0, 0, canvas.width, canvas.height);
        photo.close();
        const blob = await new Promise<Blob | null>((done) =>
            canvas.toBlob(done, 'image/jpeg', 0.85),
        );

        return blob
            ? new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', {
                  type: 'image/jpeg',
              })
            : file;
    } catch {
        return file;
    }
}
