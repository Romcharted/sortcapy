import { render, type RenderResult } from '@testing-library/react';
import type { ReactElement } from 'react';

import { PortalContainer } from '@/components/PortalContainer';
import { Toaster } from '@/components/Toaster';
import { SaveForm, SavingProvider } from '@/screens/settings/Saving';
import type { SectionId } from '@/screens/settings/sections';

/**
 * Renders a part of the settings page with what the page gives it: the
 * portal root, the toasts and the save bar.
 *
 * @param ui      Part of the page.
 * @param section Section shown.
 */
export function renderInPage(
	ui: ReactElement,
	section: SectionId = 'connection'
): RenderResult {
	return render(
		<PortalContainer>
			<Toaster>
				<SavingProvider>
					<SaveForm
						section={ section }
						onOpen={ () => undefined }
						onDone={ () => undefined }
					>
						{ ui }
					</SaveForm>
				</SavingProvider>
			</Toaster>
		</PortalContainer>
	);
}
