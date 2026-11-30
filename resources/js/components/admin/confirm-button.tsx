import { useState, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { useTrans } from '@/hooks/use-trans';

/**
 * An action behind an in-app confirmation dialog: destructive by default,
 * `tone="positive"` for confirmations like approving.
 */
export function ConfirmButton({
    children,
    title,
    description,
    confirmLabel,
    onConfirm,
    size,
    variant,
    tone = 'destructive',
    'aria-label': ariaLabel,
}: {
    children: ReactNode;
    title: string;
    description?: string;
    confirmLabel: string;
    onConfirm: () => void;
    size?: 'default' | 'sm' | 'icon';
    variant?: 'destructive' | 'ghost' | 'outline' | 'default';
    tone?: 'destructive' | 'positive';
    'aria-label'?: string;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button
                    type="button"
                    variant={
                        variant ??
                        (tone === 'positive' ? 'default' : 'destructive')
                    }
                    size={size}
                    aria-label={ariaLabel}
                >
                    {children}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    {description && (
                        <DialogDescription>{description}</DialogDescription>
                    )}
                </DialogHeader>
                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="outline">{t('Cancel')}</Button>
                    </DialogClose>
                    <Button
                        variant={
                            tone === 'positive' ? 'default' : 'destructive'
                        }
                        onClick={() => {
                            setOpen(false);
                            onConfirm();
                        }}
                    >
                        {confirmLabel}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
