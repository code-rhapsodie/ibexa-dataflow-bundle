<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Form;

/**
 * To be implemented by a DataflowType that wants one form field per option in the admin UI,
 * instead of the generic YAML textarea.
 *
 * The returned form type edits the job options array: each child field maps to one key of the options array.
 */
interface OptionsFormTypeProviderInterface
{
    /**
     * @return class-string<\Symfony\Component\Form\FormTypeInterface>
     */
    public function getOptionsFormType(): string;
}
