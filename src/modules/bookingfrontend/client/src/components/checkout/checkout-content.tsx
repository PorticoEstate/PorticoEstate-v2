'use client'
import React, {FC, useState, useMemo, useEffect} from 'react';
import CartSection from "./cart-section";
import {useBookingUser, usePartialApplications, useUpdatePartialApplication, useResourceRegulationDocuments, useResourceArticles} from "@/service/hooks/api-hooks";
import {findPendingPriceChoice, hasPendingPriceChoice, priceChoiceFieldId} from "@/components/checkout/articles/articles-section";
import { CheckoutEventDetailsData, createCheckoutEventDetailsSchema } from './checkout-event-details-schema';
import { BillingFormData } from './billing-form-schema';
import CheckoutEventDetails from "@/components/checkout/checkout-event-details";
import BillingForm from "@/components/checkout/billing-form";
import styles from './checkout.module.scss';
import {Spinner} from "@digdir/designsystemet-react";
import ApplicationCrud from "@/components/building-calendar/modules/event/edit/application-crud";
import {useCheckoutApplications, useVippsPayment, useExternalPaymentEligibility} from "@/components/checkout/hooks/checkout-hooks";
import {CheckoutSubmitError} from "@/service/api/api-utils";
import {useRouter} from "next/navigation";
import { useTrans } from '@/app/i18n/ClientTranslationProvider';
import RegulationDocuments from './regulation-documents';
import CheckoutSteps from './checkout-steps';
import {IShortResource} from "@/service/pecalendar.types";

const CheckoutContent: FC = () => {
	const t = useTrans();
    const {data: applications, isLoading: partialsLoading} = usePartialApplications();
    const {data: user, isLoading: userLoading} = useBookingUser();
    const updateMutation = useUpdatePartialApplication();
    const [eventDetails, setEventDetails] = useState<CheckoutEventDetailsData>();
    const checkoutMutation = useCheckoutApplications();
    const vippsPaymentMutation = useVippsPayment();
    const {data: paymentEligibility, isLoading: eligibilityLoading} = useExternalPaymentEligibility();
    const [billingDetails, setBillingDetails] = useState<BillingFormData>();
    const [buildingParentIds, setBuildingParentIds] = useState<Record<number, number>>({});

    // Separate applications into regular and recurring
    const {regularApplications, recurringApplications} = useMemo(() => {
        const regular: any[] = [];
        const recurring: any[] = [];
        
        applications?.list?.forEach(app => {
            if (app.recurring_info && app.recurring_info.trim() !== '') {
                recurring.push(app);
            } else {
                regular.push(app);
            }
        });
        
        return { regularApplications: regular, recurringApplications: recurring };
    }, [applications?.list]);

    // Preselect the first regular application per building when applications load
    useEffect(() => {
        if (regularApplications.length > 0 && Object.keys(buildingParentIds).length === 0) {
            const newBuildingParentIds: Record<number, number> = {};
            
            // Group applications by building and select first one as parent for each building
            regularApplications.forEach(app => {
                if (!newBuildingParentIds[app.building_id]) {
                    newBuildingParentIds[app.building_id] = app.id;
                }
            });
            
            setBuildingParentIds(newBuildingParentIds);
        }
    }, [regularApplications, buildingParentIds]);

    // Building parent ID change handler
    const handleBuildingParentIdChange = (buildingId: number, parentId: number) => {
        setBuildingParentIds(prev => ({
            ...prev,
            [buildingId]: parentId
        }));
    };

    // Validate parent ID selection per building
    const parentIdValidation = useMemo(() => {
        if (regularApplications.length === 0) {
            return { valid: true, message: null };
        }

        // Validate each building's parent selection
        for (const [buildingId, parentId] of Object.entries(buildingParentIds)) {
            const parentApp = regularApplications.find(app => app.id === parentId);
            if (!parentApp) {
                return { valid: false, message: `Parent application not found for building ID ${buildingId}` };
            }

            if (parentApp.building_id !== parseInt(buildingId)) {
                return {
                    valid: false,
                    message: `Invalid parent selection: Parent application belongs to "${parentApp.building_name}" but was selected for a different building.`
                };
            }
        }

        return { valid: true, message: null };
    }, [buildingParentIds, regularApplications]);
    const [currentApplication, setCurrentApplication] = useState<{
        application_id: number,
        date_id: number,
        building_id: number
    }>();
    const router = useRouter();

    // Extract all resources from applications with their building IDs
    const resources = useMemo(() => {
        const allApps = [...regularApplications, ...recurringApplications];
        if (allApps.length === 0) return [];

        const resourceMap = new Map<number, { id: number, building_id?: number }>();

        allApps.forEach(app => {
            if (app.resources && Array.isArray(app.resources)) {
                app.resources.forEach((resource: IShortResource) => {
                    if (resource.id) {
                        resourceMap.set(resource.id, {
                            id: resource.id,
                            building_id: resource.building_id ?? undefined
                        });
                    }
                });
            }
        });

        return Array.from(resourceMap.values());
    }, [regularApplications, recurringApplications]);

    // Save ordered resource IDs to localStorage for "last ordered" display
    const saveLastOrderedResources = () => {
        if (typeof window === 'undefined' || resources.length === 0) return;
        try {
            const stored = localStorage.getItem('last_ordered');
            const existing: number[] = stored ? JSON.parse(stored) : [];
            const newIds = resources.map(r => r.id);
            // Prepend new IDs, remove duplicates, limit to 10
            const merged = [...newIds, ...existing.filter(id => !newIds.includes(id))].slice(0, 10);
            localStorage.setItem('last_ordered', JSON.stringify(merged));
        } catch (e) {
            console.error('Error saving last ordered resources:', e);
        }
    };

    // Fetch regulation documents for all resources
    const { data: regulationDocuments, isLoading: docsLoading } = useResourceRegulationDocuments(resources);

    // A room booked through a time slot may still wait for the applicant's price
    // choice; the applications cannot be submitted until it is made
    const {data: cartArticles} = useResourceArticles({resourceIds: resources.map(resource => resource.id)});
    const pendingPriceChoice = findPendingPriceChoice(applications?.list ?? [], cartArticles ?? []);
    const pendingPriceApplicationIds = useMemo(() => new Set(
        (applications?.list ?? [])
            .filter(app => hasPendingPriceChoice(app, cartArticles ?? []))
            .map(app => app.id)
    ), [applications?.list, cartArticles]);
    const [showPriceChoiceErrors, setShowPriceChoiceErrors] = useState(false);

    // Shows the error at the field and by the submit buttons, and moves focus to the field
    const blockedByPriceChoice = (): boolean => {
        if (!pendingPriceChoice) {
            return false;
        }
        setShowPriceChoiceErrors(true);
        document.getElementById(priceChoiceFieldId(pendingPriceChoice.applicationId, pendingPriceChoice.articleMappingId))?.focus();
        return true;
    };

    // The server priced a line the applicant had not seen and stopped the submit
    // (price category hidden, ref #1477); the cart is read again and shows the amount
    const [priceSetBeforeSubmit, setPriceSetBeforeSubmit] = useState(false);
    // «Deaktiver søknad» was set on a resource in the cart after the cart was made: the server refused the submit
    // and nothing was submitted (ref #1567)
    const [deactivatedResources, setDeactivatedResources] = useState<string[] | null>(null);
    const noteRefusal = (error: unknown) => {
        if (error instanceof CheckoutSubmitError && error.isPriceSet) {
            setPriceSetBeforeSubmit(true);
        }
        if (error instanceof CheckoutSubmitError && error.isApplicationDeactivated) {
            setDeactivatedResources(error.deactivatedResourceNames);
        }
    };

    // A successful submit clears partialApplications (checkout-hooks.ts
    // onMutate/onSuccess), so this component re-renders with list.length===0
    // right as handleFormSubmit's .then() is navigating to /user/applications.
    // isPending/isSuccess cover that whole transient, so the redirect below
    // doesn't fire while a submit is in flight or has just succeeded.
    const shouldRedirectHome = !userLoading && !partialsLoading && !docsLoading && !eligibilityLoading
        && !checkoutMutation.isPending && !checkoutMutation.isSuccess
        && (!user || !applications || applications.list.length === 0);

    // Navigation belongs in an effect, not render -- a render-time router.push
    // raced the .then() navigation above and triggered React's
    // setState-during-render warning.
    useEffect(() => {
        if (shouldRedirectHome) {
            router.push('/');
        }
    }, [shouldRedirectHome, router]);

    // State to track individual document checkboxes
    const [checkedDocuments, setCheckedDocuments] = useState<Record<number, boolean>>({});

    // State to track if we should show document error
    const [showDocumentsError, setShowDocumentsError] = useState(false);

    // State to track if we should show organizer validation error
    const [showOrganizerError, setShowOrganizerError] = useState(false);

    // Reference for the documents section
    const documentsSectionRef = React.useRef<HTMLDivElement>(null);

    // Reference for the organizer field section
    const organizerSectionRef = React.useRef<HTMLDivElement>(null);

    // Custom handler for individual document consent changes
    const handleDocumentConsentChange = (documentId: number, checked: boolean) => {
        setCheckedDocuments(prev => ({
            ...prev,
            [documentId]: checked
        }));

        // If user is checking a document, clear the error state
        if (checked) {
            setShowDocumentsError(false);
        }
    };

    // Check if all documents are checked
    const areAllDocumentsChecked = useMemo(() => {
        if (!regulationDocuments || regulationDocuments.length === 0) return true;

        return regulationDocuments.every(doc => checkedDocuments[doc.id] === true);
    }, [regulationDocuments, checkedDocuments]);

    // Check if external payment should be available based on backend eligibility
    const shouldShowExternalPaymentOptions = useMemo(() => {
        return paymentEligibility?.eligible === true;
    }, [paymentEligibility]);

    // Update billing details when document consent status changes
    useEffect(() => {
        if (billingDetails && billingDetails.documentsRead !== areAllDocumentsChecked) {
            setBillingDetails(prev => {
                if (!prev) return prev;
                return {
                    ...prev,
                    documentsRead: areAllDocumentsChecked
                };
            });
        }
    }, [areAllDocumentsChecked]);

    const handleFormSubmit = async () => {
        if (process.env.NODE_ENV === 'development') {
            console.log('🐛 CheckoutContent: handleFormSubmit called');
            console.log('🐛 CheckoutContent: eventDetails:', eventDetails);
            console.log('🐛 CheckoutContent: applications:', applications);
            console.log('🐛 CheckoutContent: billingDetails:', billingDetails);
        }
        
        if (!eventDetails || !applications || !billingDetails) {
            console.log('missing Data', eventDetails, billingDetails);
            return;
        }

        if (blockedByPriceChoice()) {
            return;
        }

        // Validate organizer field using the schema
        const organizerValidation = createCheckoutEventDetailsSchema(t).safeParse(eventDetails);
        if (!organizerValidation.success) {
            // Show error state
            setShowOrganizerError(true);

            // Scroll to organizer section
            if (organizerSectionRef.current) {
                organizerSectionRef.current.scrollIntoView({
                    behavior: 'smooth',
                    block: 'start'
                });
            }

            // Don't submit the form
            return;
        }

        // Clear organizer error if validation passes
        setShowOrganizerError(false);

        // Check if documents need to be confirmed
        if (regulationDocuments && regulationDocuments.length > 0 && !areAllDocumentsChecked) {
            // Show error state
            setShowDocumentsError(true);

            // Scroll to documents section
            if (documentsSectionRef.current) {
                documentsSectionRef.current.scrollIntoView({
                    behavior: 'smooth',
                    block: 'start'
                });
            }

            // Don't submit the form
            return;
        }

        try {
            if (process.env.NODE_ENV === 'development') {
                console.log('🐛 CheckoutContent: About to call checkoutMutation.mutateAsync with data:', {
                    organizerName: eventDetails.organizerName,
                    customerType: billingDetails?.customerType || 'ssn',
                    organizationId: billingDetails.organizationId,
                    organizationNumber: billingDetails.organizationNumber,
                    organizationName: billingDetails.organizationName,
                    contactName: billingDetails.contactName,
                    contactEmail: billingDetails.contactEmail,
                    contactPhone: billingDetails.contactPhone,
                    street: billingDetails.street,
                    zipCode: billingDetails.zipCode,
                    city: billingDetails.city,
                    documentsRead: billingDetails.documentsRead,
                    building_parent_ids: buildingParentIds
                });
            }
            
            setPriceSetBeforeSubmit(false);
            setDeactivatedResources(null);
            checkoutMutation.mutateAsync({
                organizerName: eventDetails.organizerName,
                customerType: billingDetails?.customerType || 'ssn',
                organizationId: billingDetails.organizationId,
                organizationNumber: billingDetails.organizationNumber,
                organizationName: billingDetails.organizationName,
                contactName: billingDetails.contactName,
                contactEmail: billingDetails.contactEmail,
                contactPhone: billingDetails.contactPhone,
                street: billingDetails.street,
                zipCode: billingDetails.zipCode,
                city: billingDetails.city,
                documentsRead: billingDetails.documentsRead,
                building_parent_ids: buildingParentIds
            }).then(() => {
                if (process.env.NODE_ENV === 'development') {
                    console.log('🐛 CheckoutContent: checkoutMutation success, redirecting to /user/applications');
                }
                saveLastOrderedResources();
                router.push('/user/applications');
            }).catch((error) => {
                if (process.env.NODE_ENV === 'development') {
                    console.error('🐛 CheckoutContent: checkoutMutation error:', error);
                }
                console.error('Error updating applications:', error);
                noteRefusal(error);
                // TODO: Handle error (show error message to user)
            });
        } catch (error) {
            if (process.env.NODE_ENV === 'development') {
                console.error('🐛 CheckoutContent: Outer try-catch error:', error);
            }
            console.error('Error updating applications:', error);
            // TODO: Handle error (show error message to user)
        }
    };

    const handleVippsPayment = async () => {
        console.log('=== VIPPS PAYMENT CLICKED ===');
        console.log('eventDetails:', eventDetails);
        console.log('applications:', applications);
        console.log('billingDetails:', billingDetails);

        if (!eventDetails || !applications || !billingDetails) {
            console.log('missing Data for Vipps payment', eventDetails, billingDetails);
            return;
        }

        if (blockedByPriceChoice()) {
            return;
        }

        // Validate organizer field using the schema
        const organizerValidation = createCheckoutEventDetailsSchema(t).safeParse(eventDetails);
        if (!organizerValidation.success) {
            // Show error state
            setShowOrganizerError(true);

            // Scroll to organizer section
            if (organizerSectionRef.current) {
                organizerSectionRef.current.scrollIntoView({
                    behavior: 'smooth',
                    block: 'start'
                });
            }

            // Don't proceed with payment
            return;
        }

        // Clear organizer error if validation passes
        setShowOrganizerError(false);

        // Check if documents need to be confirmed
        if (regulationDocuments && regulationDocuments.length > 0 && !areAllDocumentsChecked) {
            // Show error state
            setShowDocumentsError(true);

            // Scroll to documents section
            if (documentsSectionRef.current) {
                documentsSectionRef.current.scrollIntoView({
                    behavior: 'smooth',
                    block: 'start'
                });
            }

            // Don't proceed with payment
            return;
        }

        try {
            console.log('=== CALLING VIPPS API ===');
            const paymentData = {
                organizerName: eventDetails.organizerName,
                customerType: billingDetails?.customerType || 'ssn',
                organizationId: billingDetails.organizationId,
                organizationNumber: billingDetails.organizationNumber,
                organizationName: billingDetails.organizationName,
                contactName: billingDetails.contactName,
                contactEmail: billingDetails.contactEmail,
                contactPhone: billingDetails.contactPhone,
                street: billingDetails.street,
                zipCode: billingDetails.zipCode,
                city: billingDetails.city,
                documentsRead: billingDetails.documentsRead,
                building_parent_ids: buildingParentIds
            };
            console.log('Payment data:', paymentData);

            setPriceSetBeforeSubmit(false);
            setDeactivatedResources(null);
            await vippsPaymentMutation.mutateAsync(paymentData);
            saveLastOrderedResources();
            console.log('=== VIPPS API CALL COMPLETED ===');
        } catch (error) {
            console.error('Error initiating Vipps payment:', error);
            noteRefusal(error);
            // TODO: Handle error (show error message to user)
        }
    };

    if(userLoading || partialsLoading || checkoutMutation.isPending || checkoutMutation.isSuccess || docsLoading || eligibilityLoading) {
        return <Spinner aria-label={t('bookingfrontend.loading_user_info')} />
    }

    if(!user || !applications || applications.list.length === 0) {
        return ''
    }

    return (
        <div className={styles.content}>
            <CheckoutSteps />
            <div ref={organizerSectionRef}>
                <CheckoutEventDetails 
                    user={user} 
                    partials={applications.list} 
                    onDetailsChange={setEventDetails}
                    showError={showOrganizerError}
                    onErrorClear={() => setShowOrganizerError(false)}
                />
            </div>
            <CartSection
                applications={applications.list}
                setCurrentApplication={setCurrentApplication}
                buildingParentIds={buildingParentIds}
                onBuildingParentIdChange={handleBuildingParentIdChange}
                showPriceChoiceErrors={showPriceChoiceErrors}
                pendingPriceApplicationIds={pendingPriceApplicationIds}
            />

            {process.env.NODE_ENV === 'development' && (
                <div style={{ 
                    background: '#f0f8ff', 
                    border: '1px solid #007acc', 
                    padding: '10px', 
                    margin: '10px 0',
                    borderRadius: '4px',
                    fontSize: '12px',
                    fontFamily: 'monospace'
                }}>
                    <strong>🐛 Debug: Form Validity Status</strong>
                    <div>Event Details: {eventDetails ? '✅ Valid' : '❌ Missing'}</div>
                    <div>Billing Details: {billingDetails ? '✅ Valid' : '❌ Missing'}</div>
                    <div>Organizer Valid: {eventDetails ? (createCheckoutEventDetailsSchema(t).safeParse(eventDetails).success ? '✅ Yes' : '❌ No') : '❌ N/A'}</div>
                    <div>Documents Required: {regulationDocuments?.length || 0}</div>
                    <div>Documents Checked: {areAllDocumentsChecked ? '✅ All' : '❌ Incomplete'}</div>
                    <div>Can Submit: {
                        eventDetails && 
                        billingDetails && 
                        createCheckoutEventDetailsSchema(t).safeParse(eventDetails).success &&
                        (!regulationDocuments?.length || areAllDocumentsChecked) 
                        ? '✅ Yes' : '❌ No'
                    }</div>
                </div>
            )}

            <BillingForm
                user={user}
                // The spinner above unmounts the form while submitting; a failed submit mounts it again
                // with the billing the citizen had chosen, not the profile's
                initialValues={billingDetails}
                onBillingChange={setBillingDetails}
                onSubmit={handleFormSubmit}
                onVippsPayment={shouldShowExternalPaymentOptions ? handleVippsPayment : undefined}
                paymentEligibility={paymentEligibility}
                vippsLoading={vippsPaymentMutation.isPending}
                submitting={checkoutMutation.isPending}
                documentsValidated={!regulationDocuments?.length || areAllDocumentsChecked}
                documentsSectionRef={documentsSectionRef}
                showDocumentsSection={true}
                documents={regulationDocuments || []}
                checkedDocuments={checkedDocuments}
                onDocumentCheck={handleDocumentConsentChange}
                areAllDocumentsChecked={areAllDocumentsChecked}
                showDocumentsError={showDocumentsError}
                applications={applications?.list || []}
                submitError={showPriceChoiceErrors && pendingPriceChoice
                    ? t('bookingfrontend.price_choice_required_checkout')
                    : priceSetBeforeSubmit
                        ? t('bookingfrontend.price_set_check_amount')
                        : deactivatedResources
                            ? t('bookingfrontend.application_deactivated_in_cart', {names: deactivatedResources.join(', ')})
                            : undefined}
            />

            {currentApplication && (
                <ApplicationCrud
                    onClose={() => setCurrentApplication(undefined)}
                    applicationId={currentApplication.application_id}
                    date_id={currentApplication.date_id}
                    building_id={currentApplication.building_id}
                />
            )}
        </div>
    );
};

export default CheckoutContent;