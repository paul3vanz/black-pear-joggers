import { Button } from '@black-pear-joggers/button';
import { config, post } from '@black-pear-joggers/core-services';
import { Container } from '@black-pear-joggers/container';
import { Stack } from '@black-pear-joggers/stack';
import { useState } from 'react';

interface ApiResult {
  success: boolean;
  data?: any;
  error?: string;
  timestamp: Date;
}

interface LoadingState {
  [key: string]: boolean;
}

interface CommandRun {
  command: string;
  exitCode: number | null;
  output: string;
  error: string | null;
  log: { level: string; message: string; context: unknown }[];
  logDropped: number;
  deprecationsHidden: number;
  durationMs: number;
}

/** The text of one log line, with its context (urn, error and so on) after the message. */
function logLine(line: CommandRun['log'][number]) {
  const context = line.context ? ` ${JSON.stringify(line.context)}` : '';

  return `${line.level.toUpperCase().padEnd(7)} ${line.message}${context}`;
}

/** What a command run from the tools page printed and logged. */
function CommandOutput(props: { run: CommandRun }) {
  const { run } = props;
  const failed = run.error !== null || (run.exitCode !== null && run.exitCode !== 0);

  return (
    <div>
      <p className="text-sm text-gray-600">
        <code>{run.command}</code> finished in{' '}
        {(run.durationMs / 1000).toFixed(1)}s
        {run.exitCode !== null && <> with exit code {run.exitCode}</>}.
      </p>

      {run.error && (
        <p className="text-red-700 font-medium break-words">{run.error}</p>
      )}

      {!failed && run.log.length === 0 && !run.output && (
        <p>It ran and logged nothing.</p>
      )}

      {run.output && (
        <>
          <h4 className="font-semibold">Output</h4>
          <pre className="text-sm whitespace-pre-wrap break-words bg-gray-100 p-3 rounded border max-h-96 overflow-auto">
            {run.output}
          </pre>
        </>
      )}

      {run.log.length > 0 && (
        <>
          <h4 className="font-semibold">Log ({run.log.length} lines)</h4>
          <pre className="text-sm whitespace-pre-wrap break-words bg-gray-100 p-3 rounded border max-h-96 overflow-auto">
            {run.log.map(logLine).join('\n')}
          </pre>
        </>
      )}

      {run.logDropped > 0 && (
        <p className="text-sm text-gray-600">
          {run.logDropped} more log lines were not shown.
        </p>
      )}

      {run.deprecationsHidden > 0 && (
        <p className="text-sm text-gray-600">
          {run.deprecationsHidden} PHP deprecation notices were hidden.
        </p>
      )}
    </div>
  );
}

/**
 * Say what happened in a sentence where we recognise the shape of the reply,
 * and fall back to the raw JSON where we do not. Queueing the whole club used
 * to render several hundred athlete ids into the page.
 */
function ResultBody(props: { data: any }) {
  const { data } = props;

  if (data && typeof data === 'object' && Array.isArray(data.log)) {
    return <CommandOutput run={data as CommandRun} />;
  }

  if (data && typeof data === 'object' && typeof data.queued === 'number') {
    return (
      <p>
        Queued <strong>{data.queued}</strong> athletes. They will be fetched
        when the queue next runs.
      </p>
    );
  }

  if (data && typeof data === 'object' && typeof data.affectedRows === 'number') {
    return (
      <p>
        Updated <strong>{data.affectedRows}</strong> rows.
      </p>
    );
  }

  return (
    <div className="bg-gray-100 p-3 rounded border">
      <pre className="text-sm whitespace-pre-wrap break-words max-h-96 overflow-auto">
        {typeof data === 'string' ? data : JSON.stringify(data, null, 2)}
      </pre>
    </div>
  );
}

export default function Tools() {
  const [loading, setLoading] = useState<LoadingState>({});
  const [results, setResults] = useState<{ [key: string]: ApiResult }>({});

  const isAnyLoading = Object.values(loading).some(Boolean);

  // The older buttons call open endpoints with a plain GET. Commands that run
  // on the server need the signed-in admin's token, which `post` sends.
  const handleApiCall = async (
    endpoint: string,
    buttonKey: string,
    authenticated = false
  ) => {
    setLoading((prev) => ({ ...prev, [buttonKey]: true }));

    try {
      const response = authenticated ? await post(endpoint) : await fetch(endpoint);
      const data = await response.text();

      let parsedData: any;
      try {
        parsedData = JSON.parse(data);
      } catch {
        parsedData = data;
      }

      setResults((prev) => ({
        ...prev,
        [buttonKey]: {
          success: response.ok,
          data: parsedData,
          error: response.ok
            ? undefined
            : `HTTP ${response.status}: ${response.statusText}`,
          timestamp: new Date(),
        },
      }));
    } catch (error) {
      setResults((prev) => ({
        ...prev,
        [buttonKey]: {
          success: false,
          error:
            error instanceof Error ? error.message : 'Unknown error occurred',
          timestamp: new Date(),
        },
      }));
    } finally {
      setLoading((prev) => ({ ...prev, [buttonKey]: false }));
    }
  };
  return (
    <Stack>
      <Container>
        <h1>Tools</h1>

        <h2>Fetch</h2>

        <p>
          <Button
            text={
              loading.fetchAthletes ? 'Queueing...' : 'Fetch all from Power of 10'
            }
            onClick={() =>
              handleApiCall(`${config.baseApiUrl}/fetch/athletes`, 'fetchAthletes')
            }
          />
        </p>

        <p className="text-sm text-gray-600">
          Queues every affiliated member with a Power of 10 profile. One job per
          athlete reads their page once and takes both the performances and the
          handicap off it. Nothing happens until the queue runs, which it does
          at 5am, so this returns straight away. To fetch someone now, use the
          button on their athlete page, or select them on the athletes page.
        </p>

        <p>
          <Button
            text={loading.syncMagicMile ? 'Syncing...' : 'Sync magic mile'}
            onClick={() =>
              handleApiCall(
                `${config.baseApiUrl}/magicmile/syncmagicmile`,
                'syncMagicMile'
              )
            }
          />
        </p>

        <p>
          <Button
            text={
              loading.updatePersonalBests
                ? 'Updating...'
                : 'Update personal bests'
            }
            onClick={() =>
              handleApiCall(
                `${config.baseApiUrl}/fetch/updatepersonalbests`,
                'updatePersonalBests'
              )
            }
          />
        </p>

        <h2>Run now</h2>

        <p className="text-sm text-gray-600">
          Runs a scheduled job straight away instead of waiting for its next
          turn (every 6 hours for the first two, midnight for registrations)
          and shows what it logged. A full run can take a minute or more.
        </p>

        {[
          {
            key: 'runFetchPayments',
            command: 'fetch-payments',
            text: 'Fetch payments',
            running: 'Fetching payments...',
            help: 'Downloads the payments export from MyAthletics, stores each payment, and adds an athlete for any payer who is not yet one.',
          },
          {
            key: 'runFetchMemberships',
            command: 'fetch-memberships',
            text: 'Fetch memberships',
            running: 'Fetching memberships...',
            help: 'Refreshes the membership table from England Athletics.',
          },
          {
            key: 'runProcessRegistrations',
            command: 'process-registrations',
            text: 'Process registrations',
            running: 'Processing registrations...',
            help: 'Creates registrations for new members and turns verified ones into athletes.',
          },
        ].map((job) => (
          <div key={job.key} className="mb-4">
            <p>
              <Button
                text={loading[job.key] ? job.running : job.text}
                onClick={() =>
                  // One run at a time: two fetches at once would write the same rows.
                  !isAnyLoading &&
                  handleApiCall(
                    `${config.baseApiUrl}/tools/commands/${job.command}`,
                    job.key,
                    true
                  )
                }
              />
            </p>
            <p className="text-sm text-gray-600">{job.help}</p>
          </div>
        ))}

        {Object.keys(results).length > 0 && (
          <>
            <div className="flex justify-between items-center">
              <h2>Results</h2>
              <Button
                text="Clear Results"
                onClick={() => setResults({})}
                size="sm"
              />
            </div>
            {Object.entries(results).map(([key, result]) => (
              <div key={key} className="mb-6 p-4 border rounded-lg">
                <div className="flex justify-between items-center mb-2">
                  <h3 className="text-lg font-semibold capitalize">
                    {key.replace(/([A-Z])/g, ' $1').trim()}
                  </h3>
                  <span className="text-sm text-gray-500">
                    {result.timestamp.toLocaleString()}
                  </span>
                </div>

                <div
                  className={`p-3 rounded ${
                    result.success
                      ? 'bg-green-50 border-green-200'
                      : 'bg-red-50 border-red-200'
                  } border`}
                >
                  <div className="flex items-center mb-2">
                    <span
                      className={`inline-block w-3 h-3 rounded-full mr-2 ${
                        result.success ? 'bg-green-500' : 'bg-red-500'
                      }`}
                    ></span>
                    <span className="font-medium">
                      {result.success ? 'Success' : 'Error'}
                    </span>
                  </div>

                  {result.error && (
                    <div className="text-red-700 font-medium mb-2">
                      {result.error}
                    </div>
                  )}

                  {result.data && (
                    <ResultBody data={result.data} />
                  )}
                </div>
              </div>
            ))}
          </>
        )}
      </Container>
    </Stack>
  );
}
