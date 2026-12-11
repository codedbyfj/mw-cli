<?php

declare(strict_types=1);

namespace MwCli;

use MediaWiki\Context\RequestContext;
use SMW\ProcessingErrorMsgHandler;
use SMW\Query\Query;
use SMW\Query\QueryProcessor;
use SMW\Query\QueryResult;
use SMW\Store;

/**
 * Runs Semantic MediaWiki queries for `mw ask` and `mw smw`, and fails with their errors.
 */
final class SmwQuery
{
    public function __construct(
        private readonly Store $store,
        private readonly RequestContext $context
    ) {
    }

    /**
     * A query given as #ask parameters: conditions, printouts and parameters.
     *
     * @param string[] $params
     */
    public function fromParams(array $params): QueryResult
    {
        [$query] = QueryProcessor::getQueryAndParamsFromFunctionParams(
            $params,
            SMW_OUTPUT_WIKI,
            QueryProcessor::SPECIAL_PAGE,
            false
        );
        return $this->run($query);
    }

    /**
     * A query given as conditions only, as SMW's maintenance scripts read --query.
     */
    public function fromConditions(string $conditions): QueryResult
    {
        return $this->run(
            QueryProcessor::createQuery($conditions, QueryProcessor::getProcessedParams([]))
        );
    }

    private function run(Query $query): QueryResult
    {
        // The store adds errors too, e.g. for unknown properties, and then returns no rows.
        $result = $this->store->getQueryResult($query);
        $errors = $this->englishErrors($result->getErrors());
        $errors === [] || Runner::error(implode(' ', $errors));
        return $result;
    }

    /**
     * SMW's errors in English, like mw's own. Its decoder only knows the user and content
     * language, so the user language is English for this call only.
     *
     * @param array<mixed> $errors
     * @return string[]
     */
    private function englishErrors(array $errors): array
    {
        $language = $this->context->getLanguage();
        $this->context->setLanguage('en');
        try {
            return ProcessingErrorMsgHandler::normalizeAndDecodeMessages($errors);
        } finally {
            $this->context->setLanguage($language);
        }
    }
}
