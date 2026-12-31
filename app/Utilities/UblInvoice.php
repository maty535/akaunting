<?php

namespace App\Utilities;

use App\Models\Income\Invoice;
use App\Models\Setting\Tax;
use DOMDocument;
use DOMElement;

/**
 * Generate UBL 2.1 Invoice XML compliant with Peppol BIS Billing 3.0 (EN 16931).
 */
class UblInvoice
{
    const NS_INVOICE = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
    const NS_CAC     = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
    const NS_CBC     = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';
    const NS_XMLNS   = 'http://www.w3.org/2000/xmlns/';

    /**
     * @var DOMDocument
     */
    protected $dom;

    /**
     * @var string
     */
    protected $currency = 'EUR';

    /**
     * @var array
     */
    protected $taxCache = [];

    /**
     * Generate the UBL XML document for an invoice.
     *
     * @param  Invoice  $invoice
     * @return string
     */
    public function generate(Invoice $invoice)
    {
        $this->dom = new DOMDocument('1.0', 'UTF-8');
        $this->dom->formatOutput = true;

        $this->taxCache = [];

        $currency = strtoupper(trim((string) $this->rawAttr($invoice, 'currency_code')));
        $this->currency = preg_match('/^[A-Z]{3}$/', $currency) ? $currency : 'EUR';

        $seller = $this->buildSeller($invoice);
        $buyer  = $this->buildBuyer($invoice);

        $sellerVatId = $this->vatId($seller['tax_number'], $seller['address']['country']);
        $buyerVatId  = $this->vatId($buyer['tax_number'], $buyer['address']['country']);

        // Build line data and group by VAT category + rate
        $lines  = $this->buildLines($invoice, $sellerVatId, $buyerVatId, $buyer['ico']);
        $groups = $this->buildGroups($lines);

        $lineExtensionCents = 0;
        foreach ($lines as $line) {
            $lineExtensionCents += $line['line_cents'];
        }

        // Distribute document level discount across VAT groups
        $discountCents = 0;
        foreach ($this->relationItems($invoice, 'totals') as $total) {
            if ($this->rawAttr($total, 'code') === 'discount') {
                $discountCents += (int) round(((float) $this->rawAttr($total, 'amount')) * 100);
            }
        }

        if ($discountCents > 0 && $lineExtensionCents > 0 && !empty($groups)) {
            $this->allocateAllowances($groups, min($discountCents, $lineExtensionCents), $lineExtensionCents);
        }

        $allowanceTotalCents = 0;
        $taxTotalCents       = 0;

        foreach ($groups as $key => $group) {
            $taxableCents = $group['line_cents_sum'] - $group['allowance_cents'];
            $taxCents     = 0;

            if ($group['cat'] === 'S') {
                $expectedCents = (int) round($taxableCents * ((float) $group['percent']) / 100);
                $taxCents      = (abs($group['tax_cents_sum'] - $expectedCents) < 100)
                    ? $group['tax_cents_sum']
                    : $expectedCents;

                if ($taxCents < 0) {
                    $taxCents = max(0, $expectedCents);
                }
            }

            $groups[$key]['taxable_cents']  = $taxableCents;
            $groups[$key]['tax_cents']      = $taxCents;
            $allowanceTotalCents          += $group['allowance_cents'];
            $taxTotalCents                += $taxCents;
        }

        $taxExclusiveCents = $lineExtensionCents - $allowanceTotalCents;
        $taxInclusiveCents = $taxExclusiveCents + $taxTotalCents;

        // Paid amount in invoice currency (same conversion logic as controller)
        $paid = 0.0;
        foreach ($this->relationItems($invoice, 'payments') as $payment) {
            $paymentAmount = (float) $this->rawAttr($payment, 'amount');
            $amount        = $paymentAmount;

            try {
                if ($this->rawAttr($invoice, 'currency_code') != $this->rawAttr($payment, 'currency_code')) {
                    $payment->default_currency_code = $this->rawAttr($invoice, 'currency_code');
                    $amount = (float) $payment->getDynamicConvertedAmount();
                }
            } catch (\Exception $e) {
                $amount = $paymentAmount;
            }

            $paid += $amount;
        }

        $prepaidCents = (int) round($paid * 100);

        // Root element
        $root = $this->dom->createElementNS(self::NS_INVOICE, 'Invoice');
        $this->dom->appendChild($root);
        $root->setAttributeNS(self::NS_XMLNS, 'xmlns:cac', self::NS_CAC);
        $root->setAttributeNS(self::NS_XMLNS, 'xmlns:cbc', self::NS_CBC);

        $issueDate = $this->formatDate($this->rawAttr($invoice, 'invoiced_at')) ?: date('Y-m-d');
        $dueDate   = $this->formatDate($this->rawAttr($invoice, 'due_at')) ?: $issueDate;
        $invoiceId = $this->cleanText($this->rawAttr($invoice, 'invoice_number')) ?: (string) $this->rawAttr($invoice, 'id');

        $orderNumber   = $this->cleanText($this->rawAttr($invoice, 'order_number'));
        $buyerRef      = $orderNumber !== '' ? $orderNumber : ($buyer['ico'] !== '' ? $buyer['ico'] : $invoiceId);

        $this->addCbc($root, 'UBLVersionID', '2.1');
        $this->addCbc($root, 'CustomizationID', 'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0');
        $this->addCbc($root, 'ProfileID', 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0');
        $this->addCbc($root, 'ID', $invoiceId);
        $this->addCbc($root, 'IssueDate', $issueDate);
        $this->addCbc($root, 'DueDate', $dueDate);
        $this->addCbc($root, 'InvoiceTypeCode', '380');

        $note = $this->cleanText($this->rawAttr($invoice, 'notes'));
        // Avoid UNCL4451 subject code pattern #XXX# (BR-CL-08) without dropping ordinary '#'
        $note = preg_replace('/#([A-Za-z0-9]{3})#/', '$1', $note);
        $note = trim($note);
        if ($note !== '') {
            $this->addCbc($root, 'Note', $note);
        }

        $this->addCbc($root, 'DocumentCurrencyCode', $this->currency);
        $this->addCbc($root, 'BuyerReference', $buyerRef);

        if ($orderNumber !== '') {
            $orderRef = $this->addCac($root, 'OrderReference');
            $this->addCbc($orderRef, 'ID', $orderNumber);
        }

        // Supplier
        $sellerEndpoint = $this->endpoint($seller['ico'], $seller['tax_number'], $seller['address']['country']);
        $this->buildParty($root, 'AccountingSupplierParty', $seller, $sellerVatId, $sellerEndpoint);

        // Customer
        $buyerEndpoint = $this->endpoint($buyer['ico'], $buyer['tax_number'], $buyer['address']['country']);
        $this->buildParty($root, 'AccountingCustomerParty', $buyer, $buyerVatId, $buyerEndpoint);

        // Delivery (only when delivery date is known)
        $deliveredAt = $this->formatDate($this->rawAttr($invoice, 'delivered_at'));
        if ($deliveredAt !== null) {
            $delivery = $this->addCac($root, 'Delivery');
            $this->addCbc($delivery, 'ActualDeliveryDate', $deliveredAt);
        }

        // Payment means
        $this->buildPaymentMeans($root, $invoiceId, $seller['iban'], $seller['bic']);

        // Document level allowances
        $discountReason = $this->cleanText(trans('invoices.discount'));
        if ($discountReason === '') {
            $discountReason = 'Discount';
        }

        foreach ($groups as $group) {
            if ($group['allowance_cents'] <= 0) {
                continue;
            }

            $allowance = $this->addCac($root, 'AllowanceCharge');
            $this->addCbc($allowance, 'ChargeIndicator', 'false');
            $this->addCbc($allowance, 'AllowanceChargeReason', $discountReason);
            $this->addCbc($allowance, 'Amount', $this->formatCents($group['allowance_cents']), ['currencyID' => $this->currency]);

            $this->buildTaxCategory($allowance, 'TaxCategory', $group['cat'], $group['percent'], null);
        }

        // Tax total
        $taxTotal = $this->addCac($root, 'TaxTotal');
        $this->addCbc($taxTotal, 'TaxAmount', $this->formatCents($taxTotalCents), ['currencyID' => $this->currency]);

        foreach ($groups as $group) {
            $subtotal = $this->addCac($taxTotal, 'TaxSubtotal');
            $this->addCbc($subtotal, 'TaxableAmount', $this->formatCents($group['taxable_cents']), ['currencyID' => $this->currency]);
            $this->addCbc($subtotal, 'TaxAmount', $this->formatCents($group['tax_cents']), ['currencyID' => $this->currency]);

            $exemptionReason = null;
            if ($group['cat'] === 'E') {
                $exemptionReason = !empty($group['reason']) ? $group['reason'] : 'Oslobodené od DPH';
            } elseif ($group['cat'] === 'AE') {
                $exemptionReason = 'Reverse charge';
            }

            $this->buildTaxCategory($subtotal, 'TaxCategory', $group['cat'], $group['percent'], $exemptionReason);
        }

        // Legal monetary total
        $monetaryTotal = $this->addCac($root, 'LegalMonetaryTotal');
        $this->addCbc($monetaryTotal, 'LineExtensionAmount', $this->formatCents($lineExtensionCents), ['currencyID' => $this->currency]);
        $this->addCbc($monetaryTotal, 'TaxExclusiveAmount', $this->formatCents($taxExclusiveCents), ['currencyID' => $this->currency]);
        $this->addCbc($monetaryTotal, 'TaxInclusiveAmount', $this->formatCents($taxInclusiveCents), ['currencyID' => $this->currency]);

        if ($allowanceTotalCents > 0) {
            $this->addCbc($monetaryTotal, 'AllowanceTotalAmount', $this->formatCents($allowanceTotalCents), ['currencyID' => $this->currency]);
        }

        if ($prepaidCents > 0) {
            $prepaid = min($prepaidCents, max(0, $taxInclusiveCents));
            $this->addCbc($monetaryTotal, 'PrepaidAmount', $this->formatCents($prepaid), ['currencyID' => $this->currency]);
            $this->addCbc($monetaryTotal, 'PayableAmount', $this->formatCents($taxInclusiveCents - $prepaid), ['currencyID' => $this->currency]);
        } else {
            $this->addCbc($monetaryTotal, 'PayableAmount', $this->formatCents($taxInclusiveCents), ['currencyID' => $this->currency]);
        }

        // Invoice lines
        foreach ($lines as $index => $line) {
            $lineEl = $this->addCac($root, 'InvoiceLine');
            $this->addCbc($lineEl, 'ID', (string) ($index + 1));
            $this->addCbc($lineEl, 'InvoicedQuantity', $line['qty'], ['unitCode' => $line['unit_code']]);
            $this->addCbc($lineEl, 'LineExtensionAmount', $this->formatCents($line['line_cents']), ['currencyID' => $this->currency]);

            $item = $this->addCac($lineEl, 'Item');
            $this->addCbc($item, 'Name', $line['name']);
            $this->buildTaxCategory($item, 'ClassifiedTaxCategory', $line['cat'], $line['percent'], null);

            $price = $this->addCac($lineEl, 'Price');
            $this->addCbc($price, 'PriceAmount', $line['price'], ['currencyID' => $this->currency]);
        }

        return $this->dom->saveXML();
    }

    /**
     * Build seller data from settings with company model fallback.
     *
     * @param  Invoice  $invoice
     * @return array
     */
    protected function buildSeller(Invoice $invoice)
    {
        $company = $this->relationModel($invoice, 'company');

        $companyAttr = function () use ($company) {
            foreach (func_get_args() as $key) {
                $value = $this->rawAttr($company, $key);
                if ($value !== null && trim((string) $value) !== '') {
                    return $value;
                }
            }
            return null;
        };

        $address = (string) setting('general.company_address');
        if (trim($address) === '') {
            $address = (string) $companyAttr('company_address', 'address');
        }

        $name      = $this->cleanText(setting('general.company_name')) ?: $this->cleanText($companyAttr('company_name', 'name'));
        $ico       = $this->cleanText(setting('general.company_number')) ?: $this->cleanText($companyAttr('number', 'company_number'));
        $taxNumber = $this->cleanText(setting('general.company_tax_number')) ?: $this->cleanText($companyAttr('tax_number', 'company_tax_number'));
        $iban      = $this->cleanText(setting('general.company_bank_iban')) ?: $this->cleanText($companyAttr('iban', 'company_bank_iban'));
        $bic       = $this->cleanText(setting('general.company_bank_bic')) ?: $this->cleanText($companyAttr('bic', 'company_bank_bic'));
        $phone     = $this->cleanText(setting('general.company_phone')) ?: $this->cleanText($companyAttr('phone', 'company_phone'));
        $email     = $this->cleanText(setting('general.company_email')) ?: $this->cleanText($companyAttr('email', 'company_email'));

        if ($name === '') {
            $name = 'Predávajúci';
        }

        $defaultCountry = 'SK';
        $parsed         = $this->parseAddress($address, $defaultCountry);

        return [
            'name'        => $name,
            'ico'         => $ico,
            'tax_number'  => $taxNumber,
            'address'     => $parsed,
            'iban'        => $iban,
            'bic'         => $bic,
            'phone'       => $phone,
            'email'       => $email,
        ];
    }

    /**
     * Build buyer data from invoice snapshot fields with customer fallback.
     *
     * @param  Invoice  $invoice
     * @return array
     */
    protected function buildBuyer(Invoice $invoice)
    {
        $customer = $this->relationModel($invoice, 'customer');

        $customerAttr = function ($attr) use ($customer) {
            return $this->rawAttr($customer, $attr);
        };

        $name      = $this->cleanText($this->rawAttr($invoice, 'customer_name')) ?: $this->cleanText($customerAttr('name'));
        $ico       = $this->cleanText($this->rawAttr($invoice, 'customer_company_number')) ?: $this->cleanText($customerAttr('company_number'));
        $taxNumber = $this->cleanText($this->rawAttr($invoice, 'customer_tax_number')) ?: $this->cleanText($customerAttr('tax_number'));
        $address   = (string) $this->rawAttr($invoice, 'customer_address');

        if (trim($address) === '') {
            $address = (string) $customerAttr('address');
        }

        $phone = $this->cleanText($this->rawAttr($invoice, 'customer_phone')) ?: $this->cleanText($customerAttr('phone'));
        $email = $this->cleanText($this->rawAttr($invoice, 'customer_email')) ?: $this->cleanText($customerAttr('email'));

        if ($name === '') {
            $name = 'Odberateľ';
        }

        // Use VAT country prefix as default address country if not explicitly written in address
        $defaultCountry = 'SK';
        $cleanTax       = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $taxNumber));
        if (preg_match('/^[A-Z]{2}/', $cleanTax, $m) && $this->isCountryCode($m[0])) {
            $defaultCountry = $m[0];
        }

        $parsed = $this->parseAddress($address, $defaultCountry);

        return [
            'name'       => $name,
            'ico'        => $ico,
            'tax_number' => $taxNumber,
            'address'    => $parsed,
            'phone'      => $phone,
            'email'      => $email,
        ];
    }

    /**
     * Build line data with tax category resolution.
     */
    protected function buildLines(Invoice $invoice, $sellerVatId, $buyerVatId, $buyerIco)
    {
        $lines = [];

        foreach ($this->relationItems($invoice, 'items') as $item) {
            $price = (float) $this->rawAttr($item, 'price');
            $qty   = (float) $this->rawAttr($item, 'quantity');

            $itemTotal = (float) $this->rawAttr($item, 'total');
            $lineCents = (int) round($itemTotal * 100);

            // Keep line net amount consistent with quantity * unit price (PEPPOL-EN16931-R120)
            if (abs(($lineCents / 100) - ($qty * $price)) > 0.005) {
                $lineCents = (int) round($qty * $price * 100);
            }

            $taxRateSum   = 0.0;
            $hasPositive  = false;
            $names        = [];
            $taxAmountSum = 0.0;
            $hasTaxRows   = false;

            foreach ($this->relationItems($item, 'taxes') as $itemTax) {
                $hasTaxRows = true;
                $taxId      = $this->rawAttr($itemTax, 'tax_id');
                $taxModel   = $this->findTaxModel($taxId, $this->relationModel($itemTax, 'tax'));
                $rate       = $taxModel ? (float) $this->rawAttr($taxModel, 'rate') : null;

                $taxName = '';
                if ($taxModel) {
                    $taxName = (string) $this->rawAttr($taxModel, 'name');
                }
                if (trim($taxName) === '') {
                    $taxName = (string) $this->rawAttr($itemTax, 'name');
                }

                if ($rate === null) {
                    $rate = $this->rateFromName($taxName);
                }

                if ($rate !== null) {
                    $taxRateSum += $rate;
                    if ($rate > 0) {
                        $hasPositive = true;
                    }
                }
                if (trim($taxName) !== '') {
                    $names[] = trim($taxName);
                }

                $taxAmountSum += (float) $this->rawAttr($itemTax, 'amount');
            }

            if (!$hasTaxRows) {
                $taxAmountSum = (float) $this->rawAttr($item, 'tax');
                $taxModel     = $this->findTaxModel($this->rawAttr($item, 'tax_id'), null);
                if ($taxModel) {
                    $taxName = (string) $this->rawAttr($taxModel, 'name');
                    if (trim($taxName) !== '') {
                        $names[] = trim($taxName);
                    }
                    $rate = (float) $this->rawAttr($taxModel, 'rate');
                    $taxRateSum += $rate;
                    if ($rate > 0) {
                        $hasPositive = true;
                    }
                }
            }

            $taxCents   = (int) round($taxAmountSum * 100);
            $namesLower = mb_strtolower(implode(' ', $names), 'UTF-8');

            // Ensure non-zero tax amount never ends up in a 0% bucket (Z/E/AE)
            $isExemptOrZero = preg_match('/(oslobod|exempt|vatex|§|prenesen|reverse)/u', $namesLower)
                || abs($taxCents) === 0;

            if (!$hasPositive && abs($taxCents) > 0 && !$isExemptOrZero && $lineCents > 0) {
                $taxRateSum  = round(($taxCents / $lineCents) * 100, 2);
                $hasPositive = $taxRateSum > 0;
            }

            $reason = null;

            if ($hasPositive && $taxRateSum > 0) {
                $cat        = 'S';
                $percentStr = $this->formatDecimal(round($taxRateSum, 4), 4);
            } else {
                $percentStr = '0';
                $cleanNames = $this->cleanText(implode(', ', $names));

                $isReverse = preg_match('/(prenesen|reverse)/u', $namesLower)
                    && $sellerVatId !== ''
                    && ($buyerVatId !== '' || preg_replace('/[^A-Za-z0-9]/', '', (string) $buyerIco) !== '');

                if ($isReverse) {
                    $cat    = 'AE';
                    $reason = 'Reverse charge';
                } elseif (preg_match('/(oslobod|exempt|vatex|§)/u', $namesLower)) {
                    $cat    = 'E';
                    $reason = $cleanNames !== '' ? $cleanNames : 'Oslobodené od DPH';
                } else {
                    $cat = 'Z';
                }
            }

            $name = $this->cleanText($this->rawAttr($item, 'name'));
            if ($name === '') {
                $name = '-';
            }

            $unit = $this->rawAttr($item, 'unit');
            if ($unit === null || trim((string) $unit) === '') {
                $product = $this->relationModel($item, 'item');
                $unit    = $this->rawAttr($product, 'unit');
            }

            $lines[] = [
                'name'       => $name,
                'qty'        => $this->formatDecimal($qty, 10),
                'unit_code'  => $this->unitCode($unit),
                'price'      => $this->formatDecimal($price, 10),
                'line_cents' => $lineCents,
                'tax_cents'  => $taxCents,
                'cat'        => $cat,
                'percent'    => $percentStr,
                'reason'     => $reason,
                'group_key'  => $cat . '|' . $percentStr,
            ];
        }

        if (empty($lines)) {
            // Fallback for an invoice without lines so totals remain consistent
            $amountCents = max(0, (int) round(((float) $this->rawAttr($invoice, 'amount')) * 100));
            $lines[] = [
                'name'       => $this->cleanText($this->rawAttr($invoice, 'invoice_number')) ?: '-',
                'qty'        => '1',
                'unit_code'  => 'EA',
                'price'      => $this->formatDecimal($amountCents / 100, 2),
                'line_cents' => $amountCents,
                'tax_cents'  => 0,
                'cat'        => 'Z',
                'percent'    => '0',
                'reason'     => null,
                'group_key'  => 'Z|0',
            ];
        }

        return $lines;
    }

    /**
     * Group lines by VAT category and rate.
     */
    protected function buildGroups(array $lines)
    {
        $groups = [];

        foreach ($lines as $line) {
            $key = $line['group_key'];

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'cat'            => $line['cat'],
                    'percent'        => $line['percent'],
                    'reason'         => $line['reason'],
                    'line_cents_sum' => 0,
                    'tax_cents_sum'  => 0,
                    'allowance_cents' => 0,
                ];
            }

            $groups[$key]['line_cents_sum'] += $line['line_cents'];
            $groups[$key]['tax_cents_sum']  += $line['tax_cents'];
        }

        return $groups;
    }

    /**
     * Allocate total document allowance to groups using largest remainder method (in cents).
     */
    protected function allocateAllowances(array &$groups, $totalAllowanceCents, $lineExtensionCents)
    {
        $raw       = [];
        $allocated = 0;

        foreach ($groups as $key => $group) {
            $exact             = ($totalAllowanceCents * $group['line_cents_sum']) / $lineExtensionCents;
            $base              = (int) floor($exact);
            $base              = min($base, $group['line_cents_sum']);
            $raw[$key]         = $exact - floor($exact);
            $groups[$key]['allowance_cents'] = $base;
            $allocated        += $base;
        }

        $remaining = $totalAllowanceCents - $allocated;

        if ($remaining > 0) {
            $keys = array_keys($groups);
            usort($keys, function ($a, $b) use ($raw) {
                if ($raw[$a] == $raw[$b]) {
                    return 0;
                }
                return ($raw[$a] < $raw[$b]) ? 1 : -1;
            });

            $guard = 0;
            while ($remaining > 0 && $guard < 1000000) {
                $guard++;
                $progress = false;

                foreach ($keys as $key) {
                    if ($remaining <= 0) {
                        break;
                    }
                    if ($groups[$key]['allowance_cents'] < $groups[$key]['line_cents_sum']) {
                        $groups[$key]['allowance_cents']++;
                        $remaining--;
                        $progress = true;
                    }
                }

                if (!$progress) {
                    break;
                }
            }
        }
    }

    /**
     * Render party XML block.
     */
    protected function buildParty(DOMElement $parent, $wrapperName, array $data, $vatId, array $endpoint)
    {
        $wrapper = $this->addCac($parent, $wrapperName);
        $party   = $this->addCac($wrapper, 'Party');

        $this->addCbc($party, 'EndpointID', $endpoint[1], ['schemeID' => $endpoint[0]]);

        $partyName = $this->addCac($party, 'PartyName');
        $this->addCbc($partyName, 'Name', $data['name']);

        $address = $data['address'];
        $postal  = $this->addCac($party, 'PostalAddress');
        $this->addCbc($postal, 'StreetName', $address['street']);
        $this->addCbc($postal, 'CityName', $address['city']);
        $this->addCbc($postal, 'PostalZone', $address['zip']);
        $country = $this->addCac($postal, 'Country');
        $this->addCbc($country, 'IdentificationCode', $address['country']);

        if ($vatId !== '') {
            $taxScheme = $this->addCac($party, 'PartyTaxScheme');
            $this->addCbc($taxScheme, 'CompanyID', $vatId);
            $scheme = $this->addCac($taxScheme, 'TaxScheme');
            $this->addCbc($scheme, 'ID', 'VAT');
        }

        $legalEntity = $this->addCac($party, 'PartyLegalEntity');
        $this->addCbc($legalEntity, 'RegistrationName', $data['name']);
        $icoClean = preg_replace('/[^A-Za-z0-9]/', '', $data['ico']);
        if ($icoClean !== '') {
            $this->addCbc($legalEntity, 'CompanyID', $icoClean);
        }

        $email = !empty($data['email']) && filter_var($data['email'], FILTER_VALIDATE_EMAIL) ? $data['email'] : '';
        $phone = !empty($data['phone']) ? $data['phone'] : '';

        if ($phone !== '' || $email !== '') {
            $contact = $this->addCac($party, 'Contact');
            $this->addCbc($contact, 'Telephone', $phone);
            $this->addCbc($contact, 'ElectronicMail', $email);
        }
    }

    /**
     * Render PaymentMeans block.
     */
    protected function buildPaymentMeans(DOMElement $parent, $invoiceId, $ibanRaw, $bicRaw)
    {
        $iban = strtoupper(preg_replace('/\s+/', '', (string) $ibanRaw));
        $hasIban = (bool) preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{4,30}$/', $iban);

        $paymentMeans = $this->addCac($parent, 'PaymentMeans');
        $this->addCbc($paymentMeans, 'PaymentMeansCode', $hasIban ? '30' : '1');

        // Variable symbol for payment matching
        $vsSource = (string) $invoiceId;
        if (strpos($vsSource, '-') !== false) {
            $parts    = explode('-', $vsSource);
            $vsSource = (string) end($parts);
        }
        $vsDigits = preg_replace('/[^0-9]/', '', $vsSource);
        $paymentId = $vsDigits !== '' ? $vsDigits : $this->cleanText($invoiceId);

        if ($paymentId !== '') {
            $this->addCbc($paymentMeans, 'PaymentID', $paymentId);
        }

        if ($hasIban) {
            $account = $this->addCac($paymentMeans, 'PayeeFinancialAccount');
            $this->addCbc($account, 'ID', $iban);

            $bic = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $bicRaw));
            if (preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic)) {
                $branch = $this->addCac($account, 'FinancialInstitutionBranch');
                $this->addCbc($branch, 'ID', $bic);
            }
        }
    }

    /**
     * Render TaxCategory or ClassifiedTaxCategory block.
     */
    protected function buildTaxCategory(DOMElement $parent, $name, $cat, $percent, $exemptionReason)
    {
        $category = $this->addCac($parent, $name);
        $this->addCbc($category, 'ID', $cat);
        $this->addCbc($category, 'Percent', $percent);

        if ($exemptionReason !== null && trim($exemptionReason) !== '') {
            $this->addCbc($category, 'TaxExemptionReason', $this->cleanText($exemptionReason));
        }

        $scheme = $this->addCac($category, 'TaxScheme');
        $this->addCbc($scheme, 'ID', 'VAT');
    }

    /**
     * Choose EAS scheme and value for EndpointID.
     *
     * Slovak Peppol participants use scheme 0245 with DIČ (10 digits without SK prefix).
     * Slovak IČO (0158) is used when DIČ is not available, foreign VAT IDs use their
     * country-specific EAS VAT scheme where defined.
     */
    protected function endpoint($ico, $taxNumber, $countryCode)
    {
        $countryCode = strtoupper(trim((string) $countryCode));
        $icoClean    = preg_replace('/[^0-9]/', '', (string) $ico);
        $taxClean    = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $taxNumber));

        $isSkPrefix = strpos($taxClean, 'SK') === 0;
        $isSk       = $isSkPrefix || $countryCode === 'SK';

        if ($isSk && $taxClean !== '') {
            $dicVal = $isSkPrefix ? substr($taxClean, 2) : $taxClean;
            if (ctype_digit($dicVal) && strlen($dicVal) === 10) {
                return ['0245', $dicVal];
            }
        }

        if ($isSk && $icoClean !== '') {
            return ['0158', $icoClean];
        }

        $vat = $this->vatId($taxNumber, $countryCode);
        if ($vat !== '') {
            $vatScheme = $this->vatEndpointScheme($vat);
            if ($vatScheme !== null) {
                return [$vatScheme, $vat];
            }
        }

        if ($icoClean !== '') {
            return ['0158', $icoClean];
        }

        return ['0158', '00000000'];
    }

    /**
     * Map a VAT identifier to its country-specific EAS VAT scheme (from Peppol EAS codelist).
     *
     * @return string|null
     */
    protected function vatEndpointScheme($vat)
    {
        $prefix = strtoupper(substr((string) $vat, 0, 2));

        $map = [
            'HU' => '9910',
            'AT' => '9914',
            'AD' => '9922',
            'AL' => '9923',
            'BA' => '9924',
            'BE' => '9925',
            'BG' => '9926',
            'CH' => '9927',
            'CY' => '9928',
            'CZ' => '9929',
            'DE' => '9930',
            'EE' => '9931',
            'GB' => '9932',
            'XI' => '9932',
            'EL' => '9933',
            'GR' => '9933',
            'HR' => '9934',
            'IE' => '9935',
            'LI' => '9936',
            'LT' => '9937',
            'LU' => '9938',
            'LV' => '9939',
            'MC' => '9940',
            'ME' => '9941',
            'MK' => '9942',
            'MT' => '9943',
            'NL' => '9944',
            'PL' => '9945',
            'PT' => '9946',
            'RO' => '9947',
            'RS' => '9948',
            'SI' => '9949',
            'SK' => '9950',
            'SM' => '9951',
            'TR' => '9952',
            'VA' => '9953',
            'FR' => '9957',
        ];

        return isset($map[$prefix]) ? $map[$prefix] : null;
    }

    /**
     * Format VAT identifier with ISO 3166-1 alpha-2 country prefix (BR-CO-09).
     */
    protected function vatId($taxNumber, $countryCode)
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $taxNumber));
        if (strlen($clean) < 3) {
            return '';
        }

        if (preg_match('/^[A-Z]{2}/', $clean, $m)) {
            $prefix = $m[0];
            if ($this->isCountryCode($prefix) || $prefix === 'EL' || $prefix === 'XI') {
                return $clean;
            }
        }

        $countryCode = strtoupper((string) $countryCode);
        if (!$this->isCountryCode($countryCode)) {
            $countryCode = 'SK';
        }

        $result = $countryCode . $clean;

        return strlen($result) >= 3 ? $result : '';
    }

    /**
     * Map free-text unit name to UN/ECE Rec 20 unit code (BR-CL-23).
     */
    protected function unitCode($unit)
    {
        $u = mb_strtolower(trim((string) $unit), 'UTF-8');
        $u = rtrim($u, '.');

        $map = [
            'ks'        => 'EA',
            'kus'       => 'EA',
            'kusy'      => 'EA',
            'ea'        => 'EA',
            'c62'       => 'EA',
            'pc'        => 'EA',
            'pcs'       => 'EA',
            'ks.'       => 'EA',
            'h'         => 'HUR',
            'hod'       => 'HUR',
            'hodina'    => 'HUR',
            'hodiny'    => 'HUR',
            'hr'        => 'HUR',
            'd'         => 'DAY',
            'den'       => 'DAY',
            'deň'       => 'DAY',
            'dni'       => 'DAY',
            'm'         => 'MTR',
            'bm'        => 'MTR',
            'm1'        => 'MTR',
            'm2'        => 'MTK',
            'kg'        => 'KGM',
            'g'         => 'GRM',
            'l'         => 'LTR',
            'ltr'       => 'LTR',
            'kwh'       => 'KWH',
            'bal'       => 'SET',
            'balenie'   => 'SET',
            'set'       => 'SET',
            'pr'        => 'PR',
            'pár'       => 'PR',
            'par'       => 'PR',
            'mes'       => 'MON',
            'mesiac'    => 'MON',
            'rok'       => 'ANN',
            'r'         => 'ANN',
            'týž'       => 'WEE',
            'tyz'       => 'WEE',
        ];

        return isset($map[$u]) ? $map[$u] : 'EA';
    }

    /**
     * Parse free-text address into street, city, postal zone and ISO country code.
     */
    protected function parseAddress($text, $defaultCountry = 'SK')
    {
        $raw = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $raw = str_replace(["\xc2\xa0", "\r\n", "\r"], [' ', "\n", "\n"], $raw);

        $parts = [];
        foreach (preg_split('/[\n,]+/u', $raw) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $parts[] = $part;
            }
        }

        $country = strtoupper($defaultCountry);
        if (!$this->isCountryCode($country)) {
            $country = 'SK';
        }

        if (!empty($parts)) {
            $last     = array_pop($parts);
            $mapped   = $this->countryNameToCode($last);
            if ($mapped !== null) {
                $country = $mapped;
            } else {
                array_push($parts, $last);
            }
        }

        $street = '';
        $city   = '';
        $zip    = '';
        $zipIdx = null;
        $zipLen = 0;
        $zipPos = 0;

        foreach ($parts as $idx => $part) {
            if (preg_match('/(?:^|\s)(\d{3}\s?(\d{2}))(?=\s|$)/', $part, $m, PREG_OFFSET_CAPTURE)) {
                $zipRaw = $m[1][0];
                $zip    = preg_match('/^(\d{3})\s?(\d{2})$/', $zipRaw, $zm)
                    ? $zm[1] . ' ' . $zm[2]
                    : $zipRaw;
                $zipIdx = $idx;
                $zipPos = $m[1][1];
                $zipLen = strlen($zipRaw);
                break;
            }
        }

        if ($zipIdx === null && $country === 'GB') {
            foreach ($parts as $idx => $part) {
                if (preg_match('/(?:^|\s)([A-Z]{1,2}\d[A-Z\d]?\s+\d[A-Z]{2})(?=\s|$)/i', $part, $m, PREG_OFFSET_CAPTURE)) {
                    $zipRaw = strtoupper($m[1][0]);
                    $zip    = preg_replace('/\s+/', ' ', $zipRaw);
                    $zipIdx = $idx;
                    $zipPos = $m[1][1];
                    $zipLen = strlen($zipRaw);
                    break;
                }
            }
        }

        if ($zipIdx !== null) {
            $before = trim(substr($parts[$zipIdx], 0, $zipPos), " \t-–,");
            $after  = trim(substr($parts[$zipIdx], $zipPos + $zipLen), " \t-–,");

            $streetParts = array_slice($parts, 0, $zipIdx);
            if ($before !== '' && (!empty($streetParts) || $after !== '')) {
                $streetParts[] = $before;
            }

            $street = trim(implode(' ', $streetParts));

            if ($after !== '') {
                $city = $after;
            } elseif (isset($parts[$zipIdx + 1])) {
                $city = $parts[$zipIdx + 1];
            }
        } else {
            if (isset($parts[0])) {
                $street = $parts[0];
            }
            if (isset($parts[1])) {
                $city = $parts[1];
            }
        }

        return [
            'street'  => $this->cleanText($street),
            'city'    => $this->cleanText($city),
            'zip'     => $zip,
            'country' => $country,
        ];
    }

    /**
     * Map country name to ISO alpha-2 code.
     */
    protected function countryNameToCode($name)
    {
        $key = mb_strtolower(trim($name), 'UTF-8');

        $map = [
            'sk'                => 'SK',
            'sr'                => 'SK',
            'slovensko'         => 'SK',
            'slovakia'          => 'SK',
            'slovak republic'   => 'SK',
            'cz'                => 'CZ',
            'čr'                => 'CZ',
            'cr'                => 'CZ',
            'česko'             => 'CZ',
            'cesko'             => 'CZ',
            'česká republika'   => 'CZ',
            'ceska republika'   => 'CZ',
            'czechia'           => 'CZ',
            'czech republic'    => 'CZ',
            'de'                => 'DE',
            'nemecko'           => 'DE',
            'germany'           => 'DE',
            'deutschland'       => 'DE',
            'at'                => 'AT',
            'rakúsko'           => 'AT',
            'rakusko'           => 'AT',
            'austria'           => 'AT',
            'hu'                => 'HU',
            'maďarsko'          => 'HU',
            'madarsko'          => 'HU',
            'hungary'           => 'HU',
            'pl'                => 'PL',
            'poľsko'            => 'PL',
            'polsko'            => 'PL',
            'poland'            => 'PL',
            'gb'                => 'GB',
            'uk'                => 'GB',
            'anglicko'          => 'GB',
            'united kingdom'    => 'GB',
            'great britain'     => 'GB',
            'us'                => 'US',
            'usa'               => 'US',
            'united states'     => 'US',
            'fr'                => 'FR',
            'francúzsko'        => 'FR',
            'francuzsko'        => 'FR',
            'france'            => 'FR',
            'it'                => 'IT',
            'taliansko'         => 'IT',
            'italy'             => 'IT',
            'es'                => 'ES',
            'španielsko'        => 'ES',
            'spanielsko'        => 'ES',
            'spain'             => 'ES',
            'nl'                => 'NL',
            'holandsko'         => 'NL',
            'netherlands'       => 'NL',
            'be'                => 'BE',
            'belgicko'          => 'BE',
            'belgium'           => 'BE',
            'ua'                => 'UA',
            'ukrajina'          => 'UA',
            'ukraine'           => 'UA',
            'ch'                => 'CH',
            'švajčiarsko'       => 'CH',
            'svajciarsko'       => 'CH',
            'switzerland'       => 'CH',
        ];

        if (isset($map[$key])) {
            return $map[$key];
        }

        $upper = strtoupper($key);
        if ($this->isCountryCode($upper)) {
            return $upper;
        }

        return null;
    }

    /**
     * Check if code belongs to ISO 3166-1 alpha-2.
     */
    protected function isCountryCode($code)
    {
        static $codes = null;

        if ($codes === null) {
            $list = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ '
                . 'CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR '
                . 'GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP '
                . 'KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT '
                . 'MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA '
                . 'SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM '
                . 'US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW';
            $codes = array_flip(explode(' ', $list));
        }

        return isset($codes[strtoupper((string) $code)]);
    }

    /**
     * Read a raw Eloquent attribute without triggering relation resolution or casts.
     *
     * @param  mixed  $model
     * @param  string $key
     * @return mixed
     */
    protected function rawAttr($model, $key)
    {
        if (!is_object($model) || !method_exists($model, 'getAttributes')) {
            return null;
        }

        $attrs = $model->getAttributes();

        return array_key_exists($key, $attrs) ? $attrs[$key] : null;
    }

    /**
     * Safely load an Eloquent relation collection.
     *
     * @param  mixed  $model
     * @param  string $relation
     * @return iterable
     */
    protected function relationItems($model, $relation)
    {
        if (!is_object($model)) {
            return [];
        }

        try {
            $items = $model->getRelationValue($relation);

            return $items ?: [];
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Safely load a single related model.
     *
     * @param  mixed  $model
     * @param  string $relation
     * @return mixed|null
     */
    protected function relationModel($model, $relation)
    {
        if (!is_object($model)) {
            return null;
        }

        try {
            return $model->getRelationValue($relation);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Find tax model including soft-deleted taxes.
     *
     * @param  mixed $taxId
     * @param  mixed $loaded
     * @return mixed|null
     */
    protected function findTaxModel($taxId, $loaded)
    {
        if ($loaded) {
            return $loaded;
        }

        $key = (string) $taxId;
        if ($key === '' || $key === '0') {
            return null;
        }

        if (!array_key_exists($key, $this->taxCache)) {
            try {
                $this->taxCache[$key] = Tax::withTrashed()->find($taxId);
            } catch (\Exception $e) {
                $this->taxCache[$key] = null;
            }
        }

        return $this->taxCache[$key];
    }

    /**
     * Extract VAT percentage from tax name (e.g. "DPH 20%").
     *
     * @param  string $name
     * @return float|null
     */
    protected function rateFromName($name)
    {
        if (preg_match('/(\d+(?:[.,]\d+)?)\s*%/u', (string) $name, $m)) {
            return (float) str_replace(',', '.', $m[1]);
        }

        return null;
    }

    /**
     * Clean text for safe non-empty XML output.
     */
    protected function cleanText($value)
    {
        if ($value === null) {
            return '';
        }

        $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xc2\xa0", ' ', $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        $text = preg_replace('/\s+/u', ' ', $text);

        return trim($text);
    }

    /**
     * Format date as Y-m-d.
     */
    protected function formatDate($value)
    {
        if (empty($value)) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $ts = strtotime((string) $value);

        return $ts !== false ? date('Y-m-d', $ts) : null;
    }

    /**
     * Format integer cents as decimal with 2 decimal places.
     */
    protected function formatCents($cents)
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /**
     * Format decimal number with up to $decimals decimal places, trimming trailing zeros.
     */
    protected function formatDecimal($value, $decimals)
    {
        $formatted = rtrim(rtrim(number_format((float) $value, $decimals, '.', ''), '0'), '.');

        return $formatted === '' || $formatted === '-0' ? '0' : $formatted;
    }

    /**
     * Append cbc element (skips null or empty string values to satisfy R008).
     */
    protected function addCbc(DOMElement $parent, $name, $value, array $attributes = [])
    {
        if ($value === null || $value === '') {
            return null;
        }

        $el = $this->dom->createElementNS(self::NS_CBC, 'cbc:' . $name);

        foreach ($attributes as $key => $attrValue) {
            $el->setAttribute($key, (string) $attrValue);
        }

        $el->textContent = (string) $value;
        $parent->appendChild($el);

        return $el;
    }

    /**
     * Append cac element.
     */
    protected function addCac(DOMElement $parent, $name)
    {
        $el = $this->dom->createElementNS(self::NS_CAC, 'cac:' . $name);
        $parent->appendChild($el);

        return $el;
    }
}
