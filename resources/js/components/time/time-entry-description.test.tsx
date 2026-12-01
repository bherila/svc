import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { TimeEntryDescription } from './time-entry-description';

describe('staff time wording', () => {
    it('makes inherited wording explicit', () => {
        render(
            <TimeEntryDescription
                description="Synthetic work"
                clientDescription={null}
                visible
            />,
        );
        expect(screen.getByText('Synthetic work')).toBeInTheDocument();
        expect(
            screen.getByText('Client uses work description'),
        ).toBeInTheDocument();
    });

    it('shows the client override beside the original work description', () => {
        render(
            <TimeEntryDescription
                description="Internal context"
                clientDescription="Client wording"
                visible
            />,
        );
        expect(screen.getByText('Internal context')).toBeInTheDocument();
        expect(screen.getByText('Client wording')).toBeInTheDocument();
        expect(
            screen.getByText('Client-facing description'),
        ).toBeInTheDocument();
    });

    it('does not label a saved private override as published', () => {
        render(
            <TimeEntryDescription
                description="Internal context"
                clientDescription="Not shared yet"
                visible={false}
            />,
        );
        expect(screen.getByText('Internal only')).toBeInTheDocument();
        expect(screen.queryByText('Not shared yet')).not.toBeInTheDocument();
    });
});
