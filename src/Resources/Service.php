<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\System\Components\ChangeLogWatches;
use DreamFactory\Core\System\Components\SampleFile;

class Service extends BaseSystemResource
{
    /**
     * @var string DreamFactory\Core\Models\BaseSystemModel Model Class name.
     */
    protected static $model = \DreamFactory\Core\Models\Service::class;

    /**
     * {@inheritdoc}
     *
     * A configuration is stored while the service is being filled, so the change log needs it as it was before that.
     */
    protected function handlePATCH()
    {
        return ChangeLogWatches::whileSavingServices($this->getPayloadData(), fn() => parent::handlePATCH());
    }

    /**
     * {@inheritdoc}
     *
     * One service with sample_file=true: the file of the sample database goes as well (SampleFile), and the answer has
     * `sample_file` with `deleted` and, when it is still there, the `reason`.
     */
    protected function handleDELETE()
    {
        $id = (string)$this->resource;
        if (!ctype_digit($id) || !filter_var($this->request->getParameter('sample_file'), FILTER_VALIDATE_BOOLEAN)) {
            return parent::handleDELETE();
        }
        $file = SampleFile::of((int)$id);
        $answer = parent::handleDELETE();

        return (is_array($answer) ? $answer : ['id' => (int)$id]) + ['sample_file' => $file->delete()];
    }
}
